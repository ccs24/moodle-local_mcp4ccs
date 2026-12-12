<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Text extraction with a cache keyed by content hash.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\extract;

use stored_file;
use Throwable;

/**
 * Chooses an extractor by file extension (falling back to mimetype) and caches results in local_mcp4ccs_extract.
 */
class manager {
    /** @var string Cache table. */
    public const TABLE = 'local_mcp4ccs_extract';
    /** @var int Seconds after which a cached error is retried. */
    public const ERROR_RETRY = DAYSECS;

    /** @var array<string, string> Extension => format handled by an extractor. */
    private const FORMATS = [
        'pdf' => 'pdf',
        'docx' => 'docx', 'pptx' => 'pptx', 'xlsx' => 'xlsx',
        'odt' => 'odt', 'odp' => 'odp',
        'txt' => 'plain', 'md' => 'plain', 'csv' => 'plain', 'vtt' => 'plain',
        'html' => 'html', 'htm' => 'html',
    ];

    /** @var array<string, string> Mimetype => format, for files without a known extension. */
    private const MIMETYPES = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
        'text/plain' => 'plain', 'text/markdown' => 'plain', 'text/csv' => 'plain', 'text/vtt' => 'plain',
        'text/html' => 'html',
    ];

    /**
     * Format of a file, or null when no extractor handles it.
     *
     * @param string $filename File name.
     * @param string|null $mimetype Mimetype.
     * @return string|null
     */
    public static function format_of(string $filename, ?string $mimetype): ?string {
        $ext = \core_text::strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return self::FORMATS[$ext] ?? self::MIMETYPES[(string)$mimetype] ?? null;
    }

    /**
     * Maximum file size for extraction, in bytes.
     *
     * @return int
     */
    public static function max_bytes(): int {
        $mb = (int)get_config('local_mcp4ccs', 'maxfilesize');
        return ($mb > 0 ? $mb : 50) * 1024 * 1024;
    }

    /**
     * Status to show in file listings without extracting: the cached status or a prediction.
     *
     * @param stored_file $file File.
     * @return string Cached status, 'pending' (supported, not extracted yet), no_text or too_large.
     */
    public static function predicted_status(stored_file $file): string {
        global $DB;
        $cached = $DB->get_field(self::TABLE, 'status', ['contenthash' => $file->get_contenthash()]);
        if ($cached !== false && $cached !== result::ERROR) {
            return $cached;
        }
        if (self::format_of($file->get_filename(), $file->get_mimetype()) === null) {
            return result::NO_TEXT;
        }
        if ($file->get_filesize() > self::max_bytes()) {
            return result::TOO_LARGE;
        }
        return 'pending';
    }

    /**
     * Text of a file: from the cache or extracted now and cached.
     *
     * @param stored_file $file File.
     * @return result
     */
    public function get(stored_file $file): result {
        global $DB;
        $hash = $file->get_contenthash();
        $cached = $DB->get_record(self::TABLE, ['contenthash' => $hash]);
        if ($cached && ($cached->status !== result::ERROR || $cached->timeextracted > time() - self::ERROR_RETRY)) {
            return new result($cached->status, (string)$cached->text, (int)$cached->pages);
        }
        $format = self::format_of($file->get_filename(), $file->get_mimetype());
        if ($format !== null && $file->get_filesize() > self::max_bytes()) {
            return new result(result::TOO_LARGE);
        }
        $result = $format === null ? new result(result::NO_TEXT) : $this->extract($file, $format);
        $this->store($hash, (string)$file->get_mimetype(), $result, $cached ? (int)$cached->id : null);
        return $result;
    }

    /**
     * Run an extractor on a temporary copy of the file.
     *
     * @param stored_file $file File.
     * @param string $format Format from format_of().
     * @return result
     */
    protected function extract(stored_file $file, string $format): result {
        $dir = make_request_directory();
        $path = $dir . '/source';
        try {
            $file->copy_content_to($path);
            $result = match ($format) {
                'pdf' => pdf::extract($path, (string)(get_config('local_mcp4ccs', 'pdftotextpath') ?: '/usr/bin/pdftotext'),
                    (int)(get_config('local_mcp4ccs', 'extracttimeout') ?: 30)),
                'docx' => office::docx($path),
                'pptx' => office::pptx($path),
                'xlsx' => office::xlsx($path),
                'odt' => office::odt($path),
                'odp' => office::odp($path),
                'plain' => plain::text($path),
                'html' => plain::html($path),
            };
        } catch (Throwable $failure) {
            $result = new result(result::ERROR);
        } finally {
            @unlink($path);
        }
        return $result;
    }

    /**
     * Insert or update the cache row; a concurrent insert of the same hash is ignored.
     *
     * @param string $hash Content hash.
     * @param string $mimetype Mimetype.
     * @param result $result Result.
     * @param int|null $id Existing row id.
     * @return void
     */
    private function store(string $hash, string $mimetype, result $result, ?int $id): void {
        global $DB;
        $record = (object)[
            'contenthash' => $hash, 'mimetype' => \core_text::substr($mimetype, 0, 100), 'status' => $result->status,
            'pages' => $result->pages, 'text' => $result->text, 'timeextracted' => time(),
        ];
        try {
            if ($id) {
                $record->id = $id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $DB->insert_record(self::TABLE, $record, false);
            }
        } catch (\dml_write_exception $exists) {
            // Another request cached the same content first.
            unset($exists);
        }
    }
}
