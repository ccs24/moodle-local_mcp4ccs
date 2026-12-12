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
 * Polish strings for local_mcp4ccs.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['allowedtools'] = 'Dozwolone narzędzia local_mcp dla uczestników';
$string['allowedtools_desc'] = 'Nazwy narzędzi, po jednej w wierszu, które uczestnicy (użytkownicy niebędący administratorami, bez local/mcp4ccs:fullmcp i bez prawa edycji żadnego kursu) mogą widzieć i wywoływać oprócz narzędzi mcp4ccs_*. Narzędzia zapisu (WRITE) nigdy nie są dla nich dostępne.';
$string['extractfailed'] = 'Nie udało się wyodrębnić tekstu.';
$string['extracttimedout'] = 'Przekroczono czas wyodrębniania tekstu.';
$string['extracttimeout'] = 'Limit czasu ekstrakcji (sekundy)';
$string['extracttimeout_desc'] = 'Maksymalny czas działania pdftotext dla jednego pliku.';
$string['maxfilesize'] = 'Maksymalny rozmiar pliku do ekstrakcji (MB)';
$string['maxfilesize_desc'] = 'Większe pliki są widoczne ze statusem too_large, a ich tekst nie jest wyodrębniany.';
$string['mcp4ccs:fullmcp'] = 'Korzystanie ze wszystkich narzędzi MCP bez polityki dostępu dla uczestników';
$string['mcp4ccs:readcontent'] = 'Odczyt treści aktywności przez narzędzia MCP';
$string['pdftotextmissing'] = 'pdftotext nie jest dostępny pod wskazaną ścieżką.';
$string['pdftotextpath'] = 'Ścieżka do pdftotext';
$string['pdftotextpath_desc'] = 'pdftotext z pakietu poppler-utils, używany do odczytu plików PDF.';
$string['pluginname'] = 'MCP dla CCS';
$string['privacy:metadata'] = 'Wtyczka MCP dla CCS nie przechowuje danych osobowych. Odczytuje jedynie treść kursu na potrzeby narzędzi MCP z local_mcp.';
$string['taskextractpending'] = 'Wyodrębnianie tekstu z nowych plików kursów dla MCP';
