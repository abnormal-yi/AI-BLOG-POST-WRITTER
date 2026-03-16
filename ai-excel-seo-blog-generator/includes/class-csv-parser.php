<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_CSV_Parser {

    // All supported column names
    private static $all_cols = array(
        'title', 'seo_title', 'meta_description',
        'image_prompt_1', 'image_prompt_2', 'image_prompt_3',
        'category', 'tags',
    );

    /**
     * Parse a CSV or XLSX file.
     * Returns: array( 'rows' => array, 'errors' => array, 'debug' => string )
     */
    public static function parse( $file_path ) {
        if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
            return array(
                'rows'   => array(),
                'errors' => array( 'File not found: ' . $file_path ),
                'debug'  => '',
            );
        }

        $ext = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

        if ( in_array( $ext, array( 'xlsx', 'xls' ), true ) ) {
            return self::parse_xlsx( $file_path );
        }

        return self::parse_csv( $file_path );
    }

    // ── CSV ───────────────────────────────────────────────────────────────────

    private static function parse_csv( $path ) {
        $errors = array();

        $handle = @fopen( $path, 'r' );
        if ( ! $handle ) {
            return array(
                'rows'   => array(),
                'errors' => array( 'Cannot open file.' ),
                'debug'  => 'fopen() failed on: ' . $path,
            );
        }

        // Strip UTF-8 BOM
        $start = fread( $handle, 3 );
        if ( $start !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        // Peek at first line to detect delimiter
        $first_line = fgets( $handle );
        rewind( $handle );
        // Re-skip BOM
        $check_bom = fread( $handle, 3 );
        if ( $check_bom !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        $delimiter = self::detect_delimiter( $first_line );
        $debug     = 'Delimiter: ' . ( "\t" === $delimiter ? 'TAB' : $delimiter )
                   . ' | First line: ' . substr( trim( $first_line ), 0, 100 );

        $headers = null;
        $rows    = array();
        $line_no = 0;

        while ( true ) {
            $line = fgetcsv( $handle, 4096, $delimiter );
            if ( false === $line ) {
                break;
            }
            $line_no++;

            // Skip blank lines
            if ( array( null ) === $line
                || ( 1 === count( $line ) && '' === trim( (string) $line[0] ) ) ) {
                continue;
            }

            if ( null === $headers ) {
                $headers = self::normalise_headers( $line );
                $debug  .= ' | Headers found: ' . implode( ', ', $headers );
                if ( ! in_array( 'title', $headers, true ) ) {
                    fclose( $handle );
                    return array(
                        'rows'   => array(),
                        'errors' => array( 'No "title" column found. Headers detected: ' . implode( ', ', $headers ) ),
                        'debug'  => $debug,
                    );
                }
                continue;
            }

            // Pad / trim to header count
            $count = count( $headers );
            if ( count( $line ) < $count ) {
                $line = array_pad( $line, $count, '' );
            } else {
                $line = array_slice( $line, 0, $count );
            }

            $row = array_combine( $headers, $line );

            // Fill in any missing expected columns with empty string
            foreach ( self::$all_cols as $col ) {
                if ( ! isset( $row[ $col ] ) ) {
                    $row[ $col ] = '';
                }
            }

            $title = trim( $row['title'] );
            if ( '' === $title ) {
                $errors[] = 'Row ' . ( $line_no ) . ' skipped: empty title.';
                continue;
            }

            // Sanitise each value
            foreach ( $row as $k => $v ) {
                $row[ $k ] = sanitize_text_field( trim( (string) $v ) );
            }

            $rows[] = $row;
        }

        fclose( $handle );

        return array(
            'rows'   => $rows,
            'errors' => $errors,
            'debug'  => $debug,
        );
    }

    // ── XLSX fallback ─────────────────────────────────────────────────────────

    private static function parse_xlsx( $path ) {
        $autoload = AIESG_DIR . 'vendor/autoload.php';
        if ( ! file_exists( $autoload ) ) {
            return array(
                'rows'   => array(),
                'errors' => array(),
                'debug'  => 'PhpSpreadsheet not installed. Save as CSV and re-upload.',
            );
        }

        require_once $autoload;

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load( $path );
            $sheet       = $spreadsheet->getActiveSheet();
            $data        = $sheet->toArray( null, true, true, false );
        } catch ( Exception $e ) {
            return array(
                'rows'   => array(),
                'errors' => array( 'XLSX error: ' . $e->getMessage() ),
                'debug'  => 'Exception in PhpSpreadsheet',
            );
        }

        if ( empty( $data ) ) {
            return array( 'rows' => array(), 'errors' => array( 'XLSX file is empty.' ), 'debug' => '' );
        }

        $raw_headers = array_shift( $data );
        $headers     = self::normalise_headers( $raw_headers );

        if ( ! in_array( 'title', $headers, true ) ) {
            return array(
                'rows'   => array(),
                'errors' => array( 'No "title" column in XLSX. Found: ' . implode( ', ', $headers ) ),
                'debug'  => '',
            );
        }

        $rows   = array();
        $errors = array();
        foreach ( $data as $i => $line ) {
            $count = count( $headers );
            $line  = (array) $line;
            if ( count( $line ) < $count ) {
                $line = array_pad( $line, $count, '' );
            } else {
                $line = array_slice( $line, 0, $count );
            }

            $row = array_combine( $headers, array_map( 'strval', $line ) );

            foreach ( self::$all_cols as $col ) {
                if ( ! isset( $row[ $col ] ) ) {
                    $row[ $col ] = '';
                }
            }

            $title = trim( $row['title'] );
            if ( '' === $title ) {
                $errors[] = 'Row ' . ( $i + 2 ) . ' skipped: empty title.';
                continue;
            }

            foreach ( $row as $k => $v ) {
                $row[ $k ] = sanitize_text_field( trim( $v ) );
            }

            $rows[] = $row;
        }

        return array( 'rows' => $rows, 'errors' => $errors, 'debug' => 'XLSX parsed OK' );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function detect_delimiter( $line ) {
        $counts = array(
            ','  => substr_count( $line, ',' ),
            "\t" => substr_count( $line, "\t" ),
            ';'  => substr_count( $line, ';' ),
        );
        arsort( $counts );
        reset( $counts );
        return key( $counts );
    }

    private static function normalise_headers( $raw ) {
        $headers = array();
        foreach ( $raw as $h ) {
            // lowercase, strip non-alphanumeric except underscore
            $normalised = strtolower( trim( (string) $h ) );
            $normalised = preg_replace( '/[^a-z0-9_]/', '', $normalised );
            $headers[]  = $normalised;
        }
        return $headers;
    }
}
