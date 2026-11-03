<?php
/**
 * BackShift — WordPress Backup & Migration
 *
 * @package     BackShift
 * @author      Yahakker
 * @license     GPL-2.0+
 * @link        https://wordpress.org/plugins/backshift
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * BKSH_Zip_Writer — Fast streaming ZIP writer.
 *
 * KEY CHANGES vs v1:
 *
 * 1. STREAMING I/O — large files are never loaded fully into RAM.
 *    fread() loop + hash_update_stream() for CRC — peak RAM is one 1 MB read buffer. // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
 *
 * 2. SMART COMPRESSION:
 *    - Already-compressed formats (jpg, png, mp4, zip, pdf …) → STORE (method 0).
 *      Deflating them wastes CPU and often makes them larger.
 *    - Text files < SMALL_FILE_BYTES → gzdeflate( level 1 ).
 *      Level 1 is ~4× faster than level 6 with only ~5% worse ratio.
 *    - Text files >= SMALL_FILE_BYTES → STORE (avoids large RAM spike).
 *
 * 3. INCREMENTAL CD FILE — Central Directory entries are appended to a
 *    newline-delimited JSON file on disk instead of being carried in the
 *    wp_options state blob.  For a 42 k-file site this removes ~8 MB from
 *    every update_option() call during chunking.
 *    pause() returns only one integer (offset).
 *    finalise() reads the CD file once to write the Central Directory.
 *
 * Pause / resume is identical to v1: call pause() at end of each HTTP
 * chunk, open() + add_file() on the next, finalise() once at the end.
 */
class BKSH_Zip_Writer {

    /* ── Tuning constants ───────────────────────────────── */

    /** Files smaller than this get level-1 deflate (text-like content). */
    const SMALL_FILE_BYTES = 4 * 1024 * 1024;   // 4 MB

    /** Read buffer size for streaming STORE. */
    const READ_BUFFER = 1024 * 1024;             // 1 MB

    /**
     * Extensions that are already compressed — use STORE, skip deflate entirely.
     * Keyed for O(1) isset() lookup.
     */
    const BINARY_EXTS = [
        // Images
        'jpg'=>1,'jpeg'=>1,'png'=>1,'gif'=>1,'webp'=>1,'avif'=>1,
        'ico'=>1,'bmp'=>1,'tiff'=>1,'tif'=>1,'heic'=>1,'heif'=>1,
        // Video
        'mp4'=>1,'mov'=>1,'avi'=>1,'mkv'=>1,'webm'=>1,'flv'=>1,
        'wmv'=>1,'m4v'=>1,'3gp'=>1,'ogv'=>1,
        // Audio
        'mp3'=>1,'ogg'=>1,'aac'=>1,'m4a'=>1,'flac'=>1,'wav'=>1,'wma'=>1,
        // Archives / compressed
        'zip'=>1,'gz'=>1,'bz2'=>1,'xz'=>1,'7z'=>1,'rar'=>1,'tar'=>1,
        'tgz'=>1,'tbz2'=>1,'zst'=>1,'br'=>1,'lz4'=>1,
        // Fonts (already WOFF2 compressed)
        'woff'=>1,'woff2'=>1,'eot'=>1,'ttf'=>1,'otf'=>1,
        // Binary documents (Office Open XML = zip internally)
        'pdf'=>1,'docx'=>1,'xlsx'=>1,'pptx'=>1,'odt'=>1,'ods'=>1,
        // Databases / blobs
        'sqlite'=>1,'db'=>1,'mdb'=>1,
        // Other binary
        'swf'=>1,'exe'=>1,'dll'=>1,'so'=>1,'dylib'=>1,'bin'=>1,
    ];

    /* ── Private state ──────────────────────────────────── */

    private string  $path;
    private ?string $cd_file;   // path to the incremental CD NDJSON file
    private         $fh  = null;
    private int     $offset;
    private array   $cd  = [];  // only entries added in the *current* open() session

    /**
     * @param string      $path    Path to the .zip file being written.
     * @param int         $offset  Byte offset to resume from (0 = new file).
     * @param string|null $cd_file Path to the incremental CD store file.
     *                             If null the full cd[] is carried in RAM (legacy).
     * @param array       $cd      Legacy: pre-loaded CD entries (ignored when cd_file set).
     */
    public function __construct(
        string  $path,
        int     $offset  = 0,
        ?string $cd_file = null,
        array   $cd      = []
    ) {
        $this->path    = $path;
        $this->offset  = $offset;
        $this->cd_file = $cd_file;
        // If no cd_file, fall back to old in-RAM mode for compatibility.
        if ( $cd_file === null ) {
            $this->cd = $cd;
        }
    }

    /** Open the output file for writing / appending. */
    public function open(): bool {
        $mode     = $this->offset === 0 ? 'wb' : 'r+b';
        $this->fh = @fopen( $this->path, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        if ( ! $this->fh ) return false;
        if ( $this->offset > 0 ) fseek( $this->fh, $this->offset );
        $this->cd = [];   // reset per-session accumulator
        return true;
    }

    /**
     * Add a single file.
     *
     * Uses streaming I/O — never loads more than READ_BUFFER bytes at once.
     * Returns false on any failure (unreadable file, I/O error).
     */
    public function add_file( string $disk_path, string $zip_name ): bool {
        if ( ! $this->fh ) return false;

        $file_size = @filesize( $disk_path );
        if ( $file_size === false ) return false;

        $ext        = strtolower( pathinfo( $zip_name, PATHINFO_EXTENSION ) );
        $is_binary  = isset( self::BINARY_EXTS[ $ext ] );
        $use_store  = $is_binary || $file_size >= self::SMALL_FILE_BYTES || $file_size === 0;

        if ( $use_store ) {
            return $this->add_file_store( $disk_path, $zip_name, $file_size );
        } else {
            return $this->add_file_deflate( $disk_path, $zip_name, $file_size );
        }
    }

    /* ── STORE mode — streaming, no RAM spike ───────────── */
    private function add_file_store(
        string $disk_path,
        string $zip_name,
        int    $file_size
    ): bool {

        // ① Compute CRC32 in a single streaming pass (no full load into RAM)
        $crc = $this->stream_crc32( $disk_path );
        if ( $crc === false ) return false;

        $name_len    = strlen( $zip_name );
        $dos         = $this->dos_time( time() );
        $entry_offset = $this->offset;

        // ② Write Local File Header
        $lfh = pack( 'VvvvvvVVVvv',
            0x04034b50, 20, 0,
            0,            // method = STORE
            $dos & 0xFFFF,
            ( $dos >> 16 ) & 0xFFFF,
            $crc,
            $file_size,   // comp == uncomp for STORE
            $file_size,
            $name_len,
            0
        );
        fwrite( $this->fh, $lfh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        fwrite( $this->fh, $zip_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        $this->offset += strlen( $lfh ) + $name_len;

        // ③ Stream file data in 1 MB blocks
        $rfh = @fopen( $disk_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        if ( ! $rfh ) return false;
        $written = 0;
        while ( ! feof( $rfh ) ) {
            $block = fread( $rfh, self::READ_BUFFER ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            if ( $block === false || $block === '' ) break;
            fwrite( $this->fh, $block ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            $written += strlen( $block );
        }
        fclose( $rfh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        $this->offset += $written;

        $this->save_cd_entry( $zip_name, $name_len, 0, $dos, $crc, $file_size, $file_size, $entry_offset );
        return true;
    }

    /* ── DEFLATE mode — small text files, level 1 ──────── */
    private function add_file_deflate(
        string $disk_path,
        string $zip_name,
        int    $file_size
    ): bool {

        $contents = @file_get_contents( $disk_path );
        if ( $contents === false ) return false;

        $crc      = crc32( $contents );
        $size     = strlen( $contents );

        // Level 1: fastest deflate.  Fall back to STORE if it doesn't help.
        $compressed = gzdeflate( $contents, 1 );
        unset( $contents );

        if ( $compressed === false || strlen( $compressed ) >= $size ) {
            // STORE fallback — we already have $crc and $size
            $method    = 0;
            $comp_data = @file_get_contents( $disk_path );
            if ( $comp_data === false ) return false;
            $comp_size = $size;
        } else {
            $method    = 8;
            $comp_data = $compressed;
            $comp_size = strlen( $compressed );
        }
        unset( $compressed );

        $name_len    = strlen( $zip_name );
        $dos         = $this->dos_time( time() );
        $entry_offset = $this->offset;

        $lfh = pack( 'VvvvvvVVVvv',
            0x04034b50, 20, 0,
            $method,
            $dos & 0xFFFF,
            ( $dos >> 16 ) & 0xFFFF,
            $crc,
            $comp_size,
            $size,
            $name_len,
            0
        );
        fwrite( $this->fh, $lfh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        fwrite( $this->fh, $zip_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        fwrite( $this->fh, $comp_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        $this->offset += strlen( $lfh ) + $name_len + $comp_size;

        $this->save_cd_entry( $zip_name, $name_len, $method, $dos, $crc, $comp_size, $size, $entry_offset );
        return true;
    }

    /* ── CD entry helper ────────────────────────────────── */
    private function save_cd_entry(
        string $zip_name, int $name_len,
        int $method, int $dos,
        int $crc, int $comp_size, int $size,
        int $entry_offset
    ): void {
        $this->cd[] = compact(
            'zip_name', 'name_len', 'method', 'dos',
            'crc', 'comp_size', 'size', 'entry_offset'
        );
    }

    /**
     * Pause: flush + close, persist new CD entries, return minimal state.
     * The state returned is just ONE integer — no more 8 MB cd-array blob.
     */
    public function pause(): array {
        if ( $this->fh ) {
            fflush( $this->fh );
            fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            $this->fh = null;
        }

        if ( $this->cd_file !== null && ! empty( $this->cd ) ) {
            // Append new entries as NDJSON (one JSON object per line)
            $fh = @fopen( $this->cd_file, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            if ( $fh ) {
                foreach ( $this->cd as $e ) {
                    fwrite( $fh, json_encode( $e ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
                }
                fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            }
        }

        if ( $this->cd_file !== null ) {
            // Incremental mode: only return offset (tiny)
            return [ 'offset' => $this->offset, 'cd' => [] ];
        }

        // Legacy in-RAM mode
        return [ 'offset' => $this->offset, 'cd' => $this->cd ];
    }

    /**
     * Write the Central Directory + EOCD.
     * Reads all entries from the CD file (incremental) or from $this->cd (legacy).
     */
    public function finalise(): bool {
        if ( ! $this->fh ) return false;

        // Load full CD
        $all_cd = [];
        if ( $this->cd_file !== null && file_exists( $this->cd_file ) ) {
            foreach ( file( $this->cd_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
                $e = json_decode( $line, true );
                if ( $e ) $all_cd[] = $e;
            }
        } else {
            // Legacy: cd array was kept in RAM
            $all_cd = $this->cd;
        }

        $cd_offset = $this->offset;
        $cd_data   = '';

        foreach ( $all_cd as $e ) {
            $d_time = $e['dos'] & 0xFFFF;
            $d_date = ( $e['dos'] >> 16 ) & 0xFFFF;
            $cde    = pack( 'VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0,
                $e['method'],
                $d_time, $d_date,
                $e['crc'],
                $e['comp_size'],
                $e['size'],
                $e['name_len'], 0, 0, 0, 0, 0,
                $e['entry_offset']
            );
            $cd_data .= $cde . $e['zip_name'];
        }

        fwrite( $this->fh, $cd_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        $cd_size = strlen( $cd_data );

        $eocd = pack( 'VvvvvVVv',
            0x06054b50, 0, 0,
            count( $all_cd ), count( $all_cd ),
            $cd_size, $cd_offset, 0
        );
        fwrite( $this->fh, $eocd ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        $this->fh = null;
        return true;
    }

    /** How many entries added this session. */
    public function count(): int { return count( $this->cd ); }

    /* ── Helpers ─────────────────────────────────────────── */

    /**
     * Compute CRC32 by streaming the file — never loads it into RAM.
     * Returns unsigned 32-bit integer, or false on failure.
     */
    private function stream_crc32( string $path ) {
        $ctx = hash_init( 'crc32b' );
        $fh  = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        if ( ! $fh ) return false;
        while ( ! feof( $fh ) ) {
            $block = fread( $fh, self::READ_BUFFER ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
            if ( $block === false || $block === '' ) break;
            hash_update( $ctx, $block );
        }
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- binary streaming required for ZIP
        // hash_final returns hex string like "d87f7e0c"
        // We need unsigned 32-bit int for ZIP spec.
        return hexdec( hash_final( $ctx ) );
    }

    private function dos_time( int $ts ): int {
        $d = getdate( $ts );
        return ( ( $d['year'] - 1980 ) << 25 )
            | ( $d['mon']   << 21 )
            | ( $d['mday']  << 16 )
            | ( $d['hours'] << 11 )
            | ( $d['minutes'] << 5 )
            | ( $d['seconds'] >> 1 );
    }
}
