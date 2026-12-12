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
 * Signed file identifiers for MCP tools.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use stored_file;

/**
 * Encodes (contextid, component, filearea, itemid, filepath, filename) with an HMAC, so file ids cannot be guessed.
 * A valid id is not an authorisation: file_read checks access to the activity again.
 */
final class fileid {
    /** @var string Config key of the HMAC secret, created on first use. */
    private const SECRET = 'fileidsecret';

    /**
     * Build the identifier of a stored file.
     *
     * @param stored_file $file File.
     * @return string
     */
    public static function encode(stored_file $file): string {
        $payload = self::b64(json_encode([
            (int)$file->get_contextid(), $file->get_component(), $file->get_filearea(),
            (int)$file->get_itemid(), $file->get_filepath(), $file->get_filename(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $payload . '.' . self::sign($payload);
    }

    /**
     * Verify and decode an identifier.
     *
     * @param string $id Identifier.
     * @return array{contextid: int, component: string, filearea: string, itemid: int, filepath: string, filename: string}|null
     *         Null when the id is malformed or the signature does not match.
     */
    public static function decode(string $id): ?array {
        $parts = explode('.', $id);
        if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || count($data) !== 6) {
            return null;
        }
        [$contextid, $component, $filearea, $itemid, $filepath, $filename] = $data;
        if (
            !is_int($contextid) || !is_int($itemid) || !is_string($component) || !is_string($filearea)
                || !is_string($filepath) || !is_string($filename)
        ) {
            return null;
        }
        return compact('contextid', 'component', 'filearea', 'itemid', 'filepath', 'filename');
    }

    /**
     * HMAC-SHA256 of the payload with the site secret.
     *
     * @param string $payload Encoded payload.
     * @return string
     */
    private static function sign(string $payload): string {
        $secret = get_config('local_mcp4ccs', self::SECRET);
        if (empty($secret)) {
            $secret = random_string(64);
            set_config(self::SECRET, $secret, 'local_mcp4ccs');
        }
        return self::b64(hash_hmac('sha256', $payload, $secret, true));
    }

    /**
     * URL-safe base64 without padding.
     *
     * @param string $data Binary data.
     * @return string
     */
    private static function b64(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
