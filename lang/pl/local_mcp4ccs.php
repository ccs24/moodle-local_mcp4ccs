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

$string['clienthintnone'] = 'Nie masz dostępu trenera. Jeśli właśnie otrzymałeś rolę prowadzącego w kursie, odśwież listę narzędzi konektora albo połącz go ponownie.';
$string['clienthinttrainer'] = 'Jeśli brakuje narzędzi, których się spodziewasz (np. po zapisie na nowy kurs lub aktualizacji wtyczki), odśwież listę narzędzi konektora.';
$string['extractfailed'] = 'Nie udało się wyodrębnić tekstu.';
$string['extracttimedout'] = 'Przekroczono czas wyodrębniania tekstu.';
$string['extracttimeout'] = 'Limit czasu ekstrakcji (sekundy)';
$string['extracttimeout_desc'] = 'Maksymalny czas działania pdftotext dla jednego pliku.';
$string['hiddentools_extra'] = 'Narzędzia dodatkowo ukryte przed trenerami';
$string['hiddentools_extra_desc'] = 'Nazwy narzędzi MCP, jedna na linię, ukryte przed trenerami oprócz listy domyślnej. Trenerzy nie widzą ukrytych narzędzi i nie mogą ich wywołać. Ustawienie nie dotyczy administratorów serwisu ani osób z uprawnieniem local/mcp4ccs:fullmcp. Lista domyślna działa zawsze i zmienia się razem z wtyczką: {$a}';
$string['hiddentools_shown'] = 'Wyjątki: narzędzia domyślne widoczne dla trenerów';
$string['hiddentools_shown_desc'] = 'Nazwy z listy domyślnej, jedna na linię, które trenerzy mają jednak widzieć. Nazwy spoza listy domyślnej nie mają tu znaczenia.';
$string['maxfilesize'] = 'Maksymalny rozmiar pliku do ekstrakcji (MB)';
$string['maxfilesize_desc'] = 'Większe pliki są widoczne ze statusem too_large, a ich tekst nie jest wyodrębniany.';
$string['mcp4ccs:fullmcp'] = 'Korzystanie ze wszystkich narzędzi MCP bez roli trenera w kursie';
$string['mcp4ccs:read'] = 'Korzystanie z MCP jako trener: odczyt treści kursu i wszystkie narzędzia MCP';
$string['mcp4ccs:readcontent'] = 'Odczyt treści aktywności przez narzędzia MCP';
$string['pdftotextmissing'] = 'pdftotext nie jest dostępny pod wskazaną ścieżką.';
$string['pdftotextpath'] = 'Ścieżka do pdftotext';
$string['pdftotextpath_desc'] = 'pdftotext z pakietu poppler-utils, używany do odczytu plików PDF.';
$string['pluginname'] = 'MCP dla CCS';
$string['privacy:metadata'] = 'Wtyczka MCP dla CCS nie przechowuje danych osobowych. Odczytuje i zmienia jedynie treści Moodle na potrzeby narzędzi MCP udostępnianych przez local_mcp.';
$string['taskextractpending'] = 'Wyodrębnianie tekstu z nowych plików kursów dla MCP';
