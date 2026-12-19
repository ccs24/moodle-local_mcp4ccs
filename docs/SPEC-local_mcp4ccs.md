# Specyfikacja: `local_mcp4ccs` (wersja 2)
 
Plugin Moodle dla CCS Poland (ccs24.com). Dokument dla Claude Code: buduj etapami (sekcja 8), po każdym etapie uruchom testy i zatrzymaj się na review.
 
**Zmiana względem wersji 1:** interaktywna transkrypcja pod wideo nie jest częścią tego pluginu. Robimy ją w `mod_supervideo` (osobna specyfikacja: `SPEC-supervideo-vimeo-transcript.md`). Ten plugin tylko **czyta** transkrypcje z supervideo dla AI. Dzięki temu transkrypcja pod wideo działa niezależnie od tego, czy `local_mcp4ccs` jest zainstalowany.
 
## 1. Cel
 
1. **Praca trenera z kursem przez AI**: narzędzia MCP odczytu i (od 0.4.0) zapisu, rozszerzające `local_mcp` (EduardoKrausME), dzięki którym Claude/ChatGPT trenera lub konsultanta może używać materiałów kursu jako kontekstu.
2. **Polityka dostępu**: z MCP korzystają tylko trenerzy i konsultanci (decyzja z 2026-12-17). Studenci mają wyłącznie `mcp4ccs_whoami`.
 
Plugin nie zmienia niczego w interfejsie Moodle widocznym dla uczestnika. Nie ma własnych stron dla studentów, tylko ustawienia i diagnostykę dla admina.
 
## 2. Środowisko i zależności
 
- **Moodle 5.3** (produkcja). `$plugin->requires` ustaw na numer wersji Moodle 5.3 — sprawdź go w `version.php` instancji deweloperskiej, nie zgaduj.
- PHP: zgodnie z wymaganiami Moodle 5.3.
- `$plugin->dependencies = ['local_mcp' => 2026121000];` (v1.4.17 lub nowsza).
- Integracje opcjonalne, bez twardej zależności (sprawdzaj obecność przez `core_component::get_component_directory()` / `class_exists()`): `mod_supervideo`, `mod_h5pactivity`, `mod_data`, `mod_glossary`, `mod_wiki`, `mod_lessonvideo`, `local_video_bridge`.
- Komponent: `local_mcp4ccs`, katalog `local/mcp4ccs`, repo `moodle-local_mcp4ccs`. Licencja GPL v3 or later.
- Języki: `lang/en` (wymagany) i `lang/pl`.
- Standardy: `phpcs --standard=moodle`, PHPUnit, Privacy API, PSR-4 / frankenstyle, `get_string()` dla wszystkich tekstów. Jeśli dostępny, użyj pluginu Claude Code `SaadRahman01/claude-moodle-dev`.
 
## 3. Uprawnienia (`db/access.php`)
 
| Capability | Kontekst | Domyślnie | Opis |
|---|---|---|---|
| `local/mcp4ccs:read` | course | teacher, editingteacher, manager | dostęp trenera w tym kursie (sekcja 5) |
| `local/mcp4ccs:readcontent` | module | student, teacher, editingteacher, manager | odczyt treści aktywności przez narzędzia MCP; „Zabroń” w aktywności wyklucza ją z MCP |
| `local/mcp4ccs:fullmcp` | system | manager | pełny dostęp MCP bez `local/mcp4ccs:read` (sekcja 5) |
 
## 4. Narzędzia MCP
 
Rejestracja przez `classes/mcp/provider.php` implementujący `\local_mcp\extension\read_provider_interface` (`get_read_tools()`). `local_mcp` wykrywa go automatycznie. Każde narzędzie implementuje `\local_mcp\read\tool_interface`: `get_name`, `get_title`, `get_description`, `get_input_schema`, `get_required_capability`, `resolve_context`, `execute(array $arguments, authenticated_identity $identity)`. Wzorzec: `local/mcp/tool/page/classes/read/get_content.php`.
 
Wspólne zasady:
- `get_required_capability()` zwraca `local/mcp4ccs:readcontent`, `resolve_context()` zwraca kontekst modułu (dla narzędzi kursowych — kontekst kursu i sprawdzenie per moduł w `execute()`).
- Każde narzędzie czytające treść wymaga statusu trenera w kursie, którego dotyczy wywołanie (`local\content_access`, sekcja 5). Trener w kursie X, który jest studentem w kursie Y, nie czyta przez `mcp4ccs_*` treści kursu Y. Wyjątek: `mcp4ccs_whoami`.
- Wpis, strona wiki lub plik nieistniejący i niedostępny dają ten sam błąd `not_found` (bez ujawniania, czy obiekt istnieje).
- W `execute()` dodatkowo: `get_fast_modinfo($courseid, $userid)->get_cm($cmid)->uservisible` oraz capability `view` danego modułu (np. `mod/page:view`, `mod/resource:view`, `mod/supervideo:view`).
- Treści pisane przez innych użytkowników (Database, Glossary, Wiki) zwracaj przez `\local_mcp\security\untrusted_content::text()` i bez imion/nazwisk autorów.
- Każda odpowiedź zawiera `cmid`, `name`, `url` aktywności.
- Długie treści stronicowane: parametry `offset` / `limit`, odpowiedź z `next_offset` i `total`. Domyślny limit ok. 20 000 znaków.
- Nazwy narzędzi z prefiksem `mcp4ccs_`.
- Opisy narzędzi (`get_description`) piszemy tak, żeby model wiedział, kiedy ich użyć (np. „Use to read the transcript of a recorded session…”).
 
| Narzędzie | Wejście | Zwraca |
|---|---|---|
| `mcp4ccs_whoami` | `offset`, `limit` (opcjonalnie) | Konto, jako które działa połączenie: `wwwroot`, użytkownik, `is_trainer`, kursy z aktywnym zapisem (role, grupy, `has_read`, `is_trainer_here`). Tylko dane własne; inne argumenty są ignorowane |
| `mcp4ccs_course_outline` | `courseid` | Widok kursu według uprawnień wywołującego: sekcje (nazwa, podsumowanie), aktywności (nazwa, typ, `cmid`, intro jako tekst), treść etykiet, z respektowaniem widoczności i ograniczeń dostępu. Przy aktywnościach z dostępną treścią podpowiedź, którym narzędziem ją przeczytać |
| `mcp4ccs_file_list` | `courseid` lub `cmid` | Pliki z: `mod_resource`, `mod_folder`, plików osadzonych w Page/Book/etykietach (obszary `content`, `intro`, `chapter`), załączników opisu zadań (`mod_assign`, obszar `introattachment`). Dla każdego: `fileid` (nieprzezroczysty, podpisany), nazwa, mimetype, rozmiar, `cmid`, czy tekst jest dostępny |
| `mcp4ccs_file_read` | `fileid`, `offset`, `limit` | Tekst z pliku ze stronicowaniem i znacznikami stron/slajdów |
| `mcp4ccs_h5p_read` | `cmid` lub (`cmid` Page/Book + indeks osadzenia) | Typ biblioteki (np. `H5P.CoursePresentation`) i teksty z `content.json` |
| `mcp4ccs_data_list` / `mcp4ccs_data_read` | `cmid`, `search`, `offset`, `limit` / `cmid`, `recordid` | Wpisy Database jako pary pole → wartość |
| `mcp4ccs_glossary_read` | `cmid`, `search`, `offset`, `limit` | Zatwierdzone wpisy słownika: pojęcie, aliasy, definicja |
| `mcp4ccs_wiki_list` | `cmid`, `groupid`, `offset`, `limit` (domyślnie 100 stron) | Spis stron wiki z respektowaniem trybu grupowego i indywidualnego: `pageid`, tytuł, streszczenie (pierwszy akapit, do 300 znaków, `summary_truncated`), linki do innych stron (`links`, `missing_links`), długość w znakach, czas zmiany; stronicowanie po stronach (4.0.6) |
| `mcp4ccs_wiki_search` | `cmid`, `query`, `groupid`, `limit` (domyślnie 10, do 30) | Strony wiki ze słowami w tytule lub treści, bez wielkości liter i polskich znaków; tytuł przed treścią, potem liczba trafień; fragment ok. 200 znaków (4.0.6) |
| `mcp4ccs_wiki_read` | `cmid` i `pageid` albo `pages` (do 10 tytułów lub `pageid`), `groupid`, `format` (`markdown`/`html`), `offset`, `limit`, `include_html` | Treść stron w Markdownie (domyślnie) albo jako tekst ze źródłem HTML; wersja strony do `expected_version`; do 30 000 znaków na wywołanie (4.0.6) |
| `mcp4ccs_recording_read` | `cmid`, `track` (opcjonalnie), `offset`, `limit` | Tytuł, intro, znaczniki (jeśli są) i transkrypcja nagrania jako `[mm:ss] tekst` |
| `mcp4ccs_scorm_read` | `cmid`, kurs (opcjonalnie, sprawdzany), `offset`, `limit` | Nazwa, opis, typ, struktura z `imsmanifest.xml` (organizacje i SCO w kolejności, poziom), tekst plików HTML paczki bez skryptów i stylów; przy `external`/`aiccurl` tylko opis i źródło |
| `mcp4ccs_lesson_read` | `cmid`, kurs (opcjonalnie, sprawdzany), `offset`, `limit` (strony) | Strony lekcji w kolejności nawigacji: tytuł, typ, tekst; odpowiedzi i przyciski z odpowiedzią zwrotną, punktami, poprawnością i przejściem podanym tytułem strony |
 
| `mcp4ccs_user_find` | `courseid`, `query` | Osoba do zapisu na kurs: tylko dokładny e-mail lub nazwa użytkownika, do 5 wyników. Pola tożsamości według ustawień serwisu, stan zapisu, role w kursie oraz role, które wywołujący może nadać. Uprawnienie `enrol/manual:enrol` |
| `mcp4ccs_course_create` (zapis) | `categoryid`, `fullname`, `shortname`, `summary`, `format`, `startdate` (RRRR-MM-DD), `lang` | Nowy kurs z ustawieniami domyślnymi serwisu i autor zapisany z rolą `creatornewroleid`. Wymuszony język domyślnie `pl` (4.0.6). Uprawnienie `moodle/course:create` w kategorii |
| `mcp4ccs_grading_queue` | `courseid`, `offset`, `limit` (domyślnie 50 zadań) | Zadania kursu, w których wywołujący ma `mod/assign:grade` (widoczne dla niego): termin, metoda oceniania (`simple`, `rubric`, inna), przepływ oceniania, liczba prac do oceny i lista prac (`userid`, imię i nazwisko, czas zmiany zgłoszenia, stan przepływu) z uwzględnieniem grup oddzielnych. Najpierw zadania z najstarszą nieocenioną pracą |
| `mcp4ccs_rubric_create` (zapis) | `cmid`, `name`, `description`, `criteria` (opis, poziomy: opis i punkty), `options` | Rubryka jako metoda oceniania zadania, status gotowa. Nie zastępuje istniejącego formularza. Uprawnienie `moodle/grade:managegradingforms` |
| `mcp4ccs_rubric_grade` (zapis) | `cmid`, `userid`, `criteria` (kryterium: id lub numer; poziom: id lub punkty; uwaga), `feedback`, `expected_timemodified`, `workflowstate` | Ocena rubryką przez `assign::save_grade()`, jak formularz oceniania. Uprawnienie `mod/assign:grade` |
| `mcp4ccs_folder_create` (zapis) | kurs, `section`, `name`, `intro`, `files` (`filename`, `file_base64`), `display` (`page`/`inline`), `visible` | Folder z plikami przez `add_moduleinfo()`. Uprawnienia `moodle/course:manageactivities` i `mod/folder:addinstance` |
| `mcp4ccs_supervideo_create` (zapis) | kurs, `section`, `name`, `videourl` (Vimeo, YouTube), `intro`, `completion_percent`, `visible` | Aktywność Super Video; źródło rozpoznane z tekstu adresu. Rejestrowane tylko, gdy `mod_supervideo` jest zainstalowany |
| `mcp4ccs_course_completion_set` (zapis) | kurs, `activities` (cmid), `aggregation` (`all`/`any`) | Aktywności wymagane do ukończenia kursu; zastępuje kryteria aktywności, inne typy kryteriów zostają. Uprawnienie `moodle/course:update` |
| `mcp4ccs_data_create` (zapis) | kurs, `section`, `name`, `intro`, `fields` (`name`, `type`, `description`, `required`, `options`), `approval`, `visible` | Baza danych z polami. Uprawnienia `moodle/course:manageactivities`, `mod/data:addinstance`, `mod/data:managetemplates` |
| `mcp4ccs_data_add_entry` (zapis) | `cmid`, `values` (nazwa pola → wartość, lista dla pól wielokrotnego wyboru), `groupid` | Wpis jak formularz `mod/data/edit.php`. Uprawnienie `mod/data:writeentry` |
| `mcp4ccs_wiki_create` (zapis) | kurs, `section`, `name`, `intro`, `mode` (`collaborative`/`individual`), `firstpagetitle`, `firstpagecontent` (HTML), `visible` | Wiki ze stronami HTML, opcjonalnie z treścią strony startowej. Uprawnienia `moodle/course:manageactivities`, `mod/wiki:addinstance`; z treścią także `mod/wiki:createpage`, `mod/wiki:editpage` |
| `mcp4ccs_wiki_save_page` (zapis) | `cmid`, `title`, `content` (HTML albo Markdown), `content_format` (`html`/`markdown`), `groupid`, `userid` (tylko własny), `expected_version` | Nowa strona albo nowa wersja istniejącej; Markdown zamieniany na HTML przez `markdown_to_html()`, linki `[[Tytuł]]` zostają. Uprawnienie `mod/wiki:editpage`, nowa strona także `mod/wiki:createpage` |
| `mcp4ccs_deepengage_templates` | kurs, `all_languages` | Szablony e-maili DeepEngage pasujące do języka kursu (albo wszystkie): `id`, `name`, `subject`, `lang`, początek treści (300 znaków) jako tekst. Gdy żaden nie pasuje: wszystkie z `language_fallback: true` i `note`. Rejestrowane tylko z `mod_deepengage` 0.1.2 (2026121800) lub nowszym, włączonym |
| `mcp4ccs_deepengage_create` (zapis) | kurs, `section` albo `section_name`, `name`, `intro`, `start_delay`, `next_activity_delay`, `reminder_interval` (`{value, unit}`, `hours`/`days`), `templates` (po `id` albo dokładnym `subject`, w kolejności), `stats_mode` | Aktywność DeepEngage przez `add_moduleinfo()`, **zawsze ukryta**, wyzwalacz `section_available`, `completionallactivities` = 1. Podgląd: kurs, sekcja, liczniki, tematy szablonów, tryb statystyk, liczba uczestników do przypominania, zdanie o ukryciu. Uprawnienia `moodle/course:manageactivities`, `mod/deepengage:addinstance`; wersja modułu jak wyżej |
 
### 4.0 Narzędzia zapisu
 
- Rejestracja w tym samym providerze (`write_provider_interface`, `get_write_tools()`). Klasa bazowa `classes/mcp/tool/write_tool.php`.
- Każdy zapis wymaga potwierdzenia i obsługuje `dry_run`. `is_destructive()` = prawda, gdy narzędzie usuwa lub nadpisuje dane.
- **Czytelny podgląd**: kategoria, kurs, osoba, aktywność i rola zawsze z nazwą, nie samym numerem (`classes/local/preview_labels.php`).
- Te same sprawdzenia w podglądzie i przy wykonaniu. Uprawnienie i politykę `local_mcp` sprawdza przed jednym i drugim.
- Błędne argumenty: `invalid_params` z nazwą argumentu i komunikatem dla użytkownika, już w podglądzie.

### 4.0.1 Rubryka i ocenianie (M11)

- **Rubryka**: `get_grading_manager($context, 'mod_assign', 'submissions')`, `set_active_method('rubric')`, potem `gradingform_rubric_controller::update_definition()` z danymi w formacie edytora rubryki (`NEWID…`) i statusem `DEFINITION_STATUS_READY` (20). Opcje domyślne z `get_default_options()`. Poziomy zapisywane rosnąco po punktach.
- **Przeliczenie na ocenę** (jak `gradingform_rubric_instance::get_grade()`): przy `lockzeropoints` (domyślnie) ocena = punkty / maks. punktów × maks. ocena; bez tej opcji zakres od min. do maks. punktów rozkłada się na cały zakres ocen. Przy ocenie całkowitej (skala) wynik jest zaokrąglany.
- **Ocena**: `assign::save_grade($userid, $data)` z `advancedgrading['criteria'][criterionid] = {levelid, remark}` i edytorem komentarza `assignfeedbackcomments_editor`. To ta sama ścieżka co formularz oceniania (`process_save_grade()`) i `mod_assign_external::save_grade()`. Moodle sam tworzy instancję rubryki, liczy ocenę i aktualizuje dziennik (przy przepływie oceniania dopiero w stanie `released`).
- **Kolejka**: warunek z `assign::count_submissions_need_grading_with_groups()`: zgłoszenie `submitted`, ostatnia próba, aktywny zapis, brak oceny lub zmiana po ocenie. Grupy: przy grupach oddzielnych bez `moodle/site:accessallgroups` wszystkie grupy wywołującego (strona oceniania pokazuje jedną wybraną).
- **Nieobsługiwane** (odmowa z komunikatem, w kolejce bez listy prac): zgłoszenia grupowe, anonimowe, ocenianie przez wielu oceniających.
 
### 4.0.2 Kurs po nazwie skróconej, aktywności i ukończenie (M12)

- **Kurs**: każde narzędzie `mcp4ccs_*` z parametrem kursu przyjmuje `courseid` albo `shortname` (dokładnie jeden; `file_list` dokładnie jeden z `courseid`, `shortname`, `cmid`). `shortname` dopasowywany dokładnie, bez rozróżniania wielkości liter (`classes/local/course_ref.php`). Brak kursu → `permission_denied`, ten sam kod co kurs bez statusu trenera. Wynik i podgląd zawierają `course` (`id`, `shortname`, `fullname`). Polityka bierze kurs z kontekstu, który zwraca `resolve_context()`, więc `shortname` nie wymagał zmian w `authorize_tool()`.
- **Aktywności** (`activity_create_tool`): `prepare_new_moduleinfo_data()` + `add_moduleinfo()`, jak formularz aktywności; domyślne ukończenie z ustawień kursu. Sekcja musi istnieć (bez tworzenia nowych). Widoczność domyślnie jak sekcja.
- **Pliki folderu**: format `local_mcp` (`resource_create_activity`): `filename` + `file_base64` (Base64 lub data URI, do 40 MB po zdekodowaniu), dekodowanie przez `local_mcp\course\activity_upload::decode()`, pliki w obszarze szkiców użytkownika, potem `mod_folder/content`. Limit rozmiaru: `get_user_max_upload_file_size()` dla kursu. Nazwy unikalne bez rozróżniania wielkości liter. Do 50 plików w wywołaniu.
- **Super Video 3.4.3**: `origem` = `vimeo`/`youtube`, `videourl` = adres, rozpoznanie przez `mod_supervideo\util\source_url_parser` (Vimeo z hashem w ścieżce lub `?h=`). Pozostałe pola jak domyślne w formularzu: `showcontrols`, `autoplay` z ustawień wtyczki, `grade_approval` 0, `completionpercent` 0, bez znaczników i napisów. `completion_percent` ustawia ukończenie automatyczne. Uwaga: dla YouTube sam `supervideo_add_instance()` pobiera rozmiar odtwarzacza z `youtube.com/oembed` (tak samo przy formularzu); narzędzie niczego nie pobiera.
- **Ukończenie kursu**: jak `course/completion.php` (`completion_criteria_activity::update_config()`, `completion_aggregation` dla typu aktywności, zdarzenie `course_completion_updated`), z tą różnicą, że usuwane są tylko kryteria aktywności, a nie wszystkie. Odmowa, gdy `completion_info::is_course_locked()` (są wiersze `course_completion_crit_compl`).
- **Odblokowanie oceny (sprawdzone w M12)**: ocena w stanie `readyforrelease` → `assign_set_marking_workflow` (`state` = `inmarking`, `expected_state` = `readyforrelease`) → ponowne `mcp4ccs_rubric_grade`. To zalecana kolejność. Działa dla roli z `mod/assign:reviewgrades` lub `managegrades` (domyślnie `editingteacher`).

### 4.0.3 Baza danych i Wiki (M13)

- **Pliki w narzędziach mcp4ccs** (decyzja właściciela, 2026-12-18): Base64 w treści wywołania, bez uploadu segmentowanego. Opisy narzędzi z plikami mówią: do kilku MB, większe pliki trener wgrywa w przeglądarce.
- **Baza, pola**: jak `mod/data/field.php` (dodanie pola): `data_get_field_new()`, `validate()`, `define_field()`, `insert_field()`, `data_append_new_field_to_templates()`. Obsługiwane typy: `text`, `textarea`, `number`, `url`, `date`, `menu`, `radiobutton`, `checkbox`, `multimenu`; `file`, `picture`, `latlong` → `invalid_params` z listą obsługiwanych. Wartości domyślne formularza pola: bez autolinku (text, url), textarea 60 × 35, bez plików. Nazwy pól unikalne bez rozróżniania wielkości liter, opcje niepuste i unikalne.
- **Baza, szablony**: nowa Baza ma puste szablony, a `manager::get_template()` generuje domyślne w locie (`data_generate_default_template()`), tak jak po utworzeniu Bazy w przeglądarce. Dlatego `data_append_new_field_to_templates()` przy nowej Bazie nic nie zmienia.
- **Baza, wpis**: jak `mod/data/edit.php`: dane formularza (`field_<id>`, podpola `_0` adresu, `_day`/`_month`/`_year` daty, `_content1` formatu textarea), `data_process_submission()`, `data_add_record()`, `data_add_fields_contents_to_new_record()`. Przed tym narzędzie samo sprawdza wymagane pola, liczbę (`is_numeric`), adres (`http(s)://`, `PARAM_URL`), datę (RRRR-MM-DD) i opcje, bo Moodle tych formatów nie sprawdza. Daty zapisywane o północy strefy użytkownika, jak w formularzu.
- **Baza, zatwierdzanie**: `data_add_record()` zatwierdza wpis od razu, gdy autor ma `mod/data:approve` (domyślnie `teacher` i `editingteacher`); przy Bazie z zatwierdzaniem wpis trenera bez tego prawa czeka. Podgląd pokazuje `needs_approval`, wynik `approved`.
- **Grupy** (Baza i Wiki, `classes/local/activity_groups.php`): bez `groupid` narzędzie bierze jedyną grupę, w której wywołujący może pisać; przy kilku prosi o `groupid` i podaje listę. Kto może pisać w grupie, rozstrzyga moduł: `data_user_can_add_entry()` i `wiki_user_can_edit()`.
- **Wiki, strony**: jak edytor wiki i `mod_wiki_external::new_page()`/`edit_page()`: `wiki_create_page()` (pusta wersja 0), `wiki_save_page()` (wersje 1, 2, …), `wiki_delete_locks()` tylko dla własnych blokad. Format stron `html`; strony w innym formacie nie są edytowane. Podwiki: współpraca bez grup → wspólne; grupy → podwiki grupy; tryb indywidualny → tylko własne (`userid` innej osoby → odmowa, także dla roli z `mod/wiki:managewiki`). Brakujące podwiki powstaje przy zapisie (`wiki_add_subwiki()`), jak w Moodle.
- **Wiki, wersje i blokady**: edycja wymaga `expected_version` równej bieżącej wersji, inaczej `page_changed` (409). Aktywna blokada innej osoby (`wiki_locks.lockedat` w przyszłości) → `page_locked` (409) z imieniem i nazwiskiem oraz czasem; cudzych blokad narzędzie nie usuwa.
- **Wiki bez treści strony startowej**: brak stron i podwiki; Moodle tworzy stronę startową (`firstpagetitle`), gdy ktoś z prawem `mod/wiki:createpage` pierwszy otworzy wiki.

### 4.0.4 SCORM, lekcja i H5P (M15)

- **Wspólne dla nowych narzędzi odczytu** (`classes/local/activity_reader.php`): aktywność po `cmid`, kurs (`courseid` albo `shortname`) opcjonalnie i sprawdzany. Nieistniejąca aktywność, aktywność w innym kursie i niedostępna dają ten sam błąd `permission_denied`; inny typ aktywności (już po sprawdzeniu dostępu) daje `invalid_params`. Oznaczenie treści niezaufanej dodaje `local_mcp` do każdego wyniku odczytu (`content_warning`).
- **SCORM, struktura**: z `scorm_scoes`, czyli z `imsmanifest.xml` sparsowanego przez Moodle przy wgraniu (tytuł, kolejność `sortorder`, rodzic). Poziom liczony z rodzica, rodzaj `organization`/`sco`/`asset`/`item`.
- **SCORM, tekst**: pliki obszaru `mod_scorm/content` (paczka rozpakowana przez Moodle; typy `local` i `localsync`). Najpierw pliki startowe SCO w kolejności struktury (nagłówek z tytułem SCO), potem pozostałe HTML według ścieżki. Z każdego pliku: tytuł i tekst `<body>` bez `script`, `style`, `noscript`, `template`, `svg` i komentarzy, przez `clean_text()` i `text::from_html()`; powtórzone teksty pomijane. Limity: 300 plików HTML, 2 MB na plik, 20 MB na wywołanie; tekst stronicowany (domyślnie 30 000 znaków).
- **SCORM, czego nie czytamy**: pliki JS (Articulate Storyline i Rise, iSpring trzymają tam treść w formatach własnych, często zakodowaną), multimedia i inne pliki binarne. Wynik podaje ich liczbę, rozpoznane narzędzie autorskie, a gdy HTML ma mało tekstu przy plikach JS, `content_note`. `external` i `aiccurl`: status `external`, źródło (`reference`), opis i struktura, bez treści.
- **SCORM, bez cache**: tekst powstaje przy wywołaniu (typowa paczka: kilkadziesiąt plików HTML), bez tabeli `local_mcp4ccs_extract`; limity bajtów ograniczają czas.
- **Lekcja**: `lesson::load_all_pages()`, kolejność po `prevpageid`/`nextpageid` (strony spoza łańcucha na końcu). Pola surowe (`properties()`), bo `lesson_page::get_contents()` wymaga `$PAGE->cm`. Poprawność odpowiedzi jak w `lesson_page::check_answer()`: przy własnej punktacji `score > 0`, inaczej `lesson::jumpto_is_correct()`. Przejścia specjalne po angielsku (`next page`, `end of lesson`, …), pozostałe tytułem strony. Limity: 15 000 znaków strony, 2 000 odpowiedzi, 60 000 na wywołanie (pierwsza strona zawsze), domyślnie 30 stron.
- **H5P, czysty tekst**: pola według `semantics.json` biblioteki (z paczki, katalog `Biblioteka-x.y/`; inaczej z tabeli `h5p_libraries`, ta sama wersja główna, najwyższa podrzędna). Zostają typy `text` i `html`; pomijane: `select`, `boolean`, `number`, media, pola `common` (napisy interfejsu), widżety `colorSelector` i `none` oraz grupy ustawień (`behaviour`, `l10n`, `a11y`, `override` …). Zagnieżdżone typy treści (`library`) czytane według własnej semantyki; grupa z jednym polem bywa zapisana bez poziomu grupy (H5P), co jest obsłużone. Bez semantyki: lista kluczy `SKIP` + `FALLBACK_SKIP` oraz klucze kończące się na `Label`/`Button`.
- **H5P, poprawne odpowiedzi**: z `include_answers` odpowiedź z `correct: true` dostaje przedrostek `[correct] `, a pierwsza odpowiedź `H5P.SingleChoiceSet` (tam pierwsza jest poprawna) też. Słowa kluczowe slajdów `H5P.CoursePresentation` (`keywords`) to tytuły, więc filtr odpowiedzi ich nie usuwa.
- **`course_outline`**: `read_with` dla `scorm` → `mcp4ccs_scorm_read`, dla `lesson` → `mcp4ccs_lesson_read` (zamiast `lesson_get_navigation` z wymogiem `mod/lesson:edit`), dla `h5pactivity` → `mcp4ccs_h5p_read` jak dotąd.

### 4.1 Pliki — wyciąganie tekstu
 
- Klasa `\local_mcp4ccs\extract\manager` ze strategiami:
  - PDF: `pdftotext -layout` (poppler-utils; ścieżka w ustawieniach, sprawdzana w diagnostyce). Podział na strony po `\f`.
  - DOCX / PPTX / XLSX / ODT / ODP: `ZipArchive` + parsowanie XML (PPTX: tekst per slajd, z notatkami).
  - TXT, MD, HTML, CSV, VTT: bezpośrednio (HTML przez `html_to_text`).
  - Pozostałe typy i PDF bez warstwy tekstowej: status `no_text` / `needs_ocr`, bez treści. OCR poza zakresem.
- Cache: tabela `local_mcp4ccs_extract` (`contenthash` unique, `mimetype`, `status`, `pages`, `text` longtext, `timeextracted`). Ekstrakcja leniwa przy pierwszym odczycie + zadanie zaplanowane `\local_mcp4ccs\task\extract_pending` dla nowych plików.
- Limity w ustawieniach: maks. rozmiar pliku do ekstrakcji (domyślnie 50 MB), timeout procesu (30 s).
- `fileid`: zakodowane `(contextid, component, filearea, itemid, filepath, filename)` z HMAC, żeby nie dało się zgadywać plików. Przy odczycie ponowne sprawdzenie uprawnień do modułu.
- Uruchamianie `pdftotext` przez `\core\process` / `proc_open` z tablicą argumentów (bez interpolacji powłoki), na kopii pliku w katalogu tymczasowym Moodle.
 
### 4.2 H5P
 
- Źródło 1: paczka `.h5p` z obszaru plików `mod_h5pactivity` / `package` → `ZipArchive` → `content/content.json` i `h5p.json` (biblioteka główna).
- Źródło 2: tabela core `h5p` (`jsoncontent`), jeśli rekord istnieje.
- Dla treści z banku treści osadzonych w Page/Book: rozpoznaj osadzenia (`/h5p/embed.php?url=…`, pluginfile do `.h5p`) i rozwiąż je do plików.
- Ekstrakcja: rekurencyjne przejście po JSON, zbieranie pól tekstowych, `strip_tags`, deduplikacja.
- **Filtr odpowiedzi**: usuwaj pola ujawniające rozwiązania (`correct`, `isCorrect`, `correctAnswer`, `answers` z flagą poprawności, `tipsAndFeedback`, `feedback`, `chosenFeedback`, `notChosenFeedback`, znaczniki `*poprawna*` w H5P.MarkTheWords / Blanks / DragText). Dla użytkowników z `mod/h5pactivity:reviewattempts` filtr można wyłączyć parametrem `include_answers`.
 
### 4.3 Database (`mod_data`)
 
- Użyj istniejących zewnętrznych funkcji `mod_data` (`mod_data_get_entries`, `mod_data_search_entries`) albo ich wewnętrznych odpowiedników, żeby zachować logikę zatwierdzania, trybu grupowego i „wymaganych wpisów przed obejrzeniem cudzych”. Zweryfikuj ich sygnatury i zwracane struktury na 5.3.
- Pola plikowe i obrazkowe: tylko nazwy plików (opcjonalnie `fileid` do `mcp4ccs_file_read`).
 
### 4.4 Nagrania (`mcp4ccs_recording_read`)
 
Adaptery w `classes/recording/`, wspólny interfejs `source_interface` (`supports(cm_info $cm): bool`, `read(cm_info $cm, int $userid, array $options): recording`). Kolejność:
 
1. **`mod_supervideo`** (główne źródło):
   - Ścieżki transkrypcji z tabeli `supervideo_caption` i obszaru plików `mod_supervideo` / `captions` (itemid = id ścieżki). Używaj API supervideo (`\mod_supervideo\caption\repository::all()` i pokrewnych), nie zapytań do tabel, jeśli API to umożliwia.
   - Tylko ścieżki plikowe (`source = file`). Ścieżki z zewnętrznym URL: zwróć etykietę ze statusem `external_track`, bez pobierania (zgodnie z zasadą `local_mcp`, że serwer nie pobiera dowolnych zdalnych URL).
   - Parsowanie VTT po stronie serwera: własny `\local_mcp4ccs\recording\vtt_parser` (bloki `NOTE`/`STYLE`/`REGION` pomijane, tagi usuwane, `<v Name>` → prefiks `Name: `).
   - Wiele ścieżek (np. językowych): domyślnie ścieżka oznaczona jako domyślna lub pierwsza; parametr `track` wybiera inną; odpowiedź zawiera listę dostępnych ścieżek.
   - Działa dla źródeł `upload`, `link` oraz `vimeo` (to ostatnie po wdrożeniu PR z `SPEC-supervideo-vimeo-transcript.md`). Jeśli w danej wersji supervideo `repository` odmawia ścieżek dla Vimeo — zwróć status `no_transcript` zamiast błędu.
   - **Respektuj ustawienie `transcriptenabled` aktywności**: jeśli trener wyłączył transkrypcję, narzędzie zwraca tylko tytuł i intro ze statusem `transcript_disabled` (opcja w ustawieniach pluginu pozwala to zmienić).
   - Znaczniki (markers) supervideo, jeśli aktywność je ma: lista `[mm:ss] etykieta` jako spis treści nagrania.
2. **`local_video_bridge`** (dla `mod_videoprogress` i pokrewnych, jeśli zainstalowane): `caption\manager::get_tracks_for_media()`.
3. **Brak transkrypcji** → tytuł i intro ze statusem `no_transcript`.
 
Etap 2: adapter `mod_lessonvideo` (rozdziały z `lessonvideo_chapters` jako spis treści).
 
## 5. Polityka dostępu: tylko trenerzy
 
- `lib.php`: `function local_mcp4ccs_mcp_access_policy(): \local_mcp\extension\access_policy_interface` zwracający `\local_mcp4ccs\mcp\access_policy` (interfejs ma metody `tool_visible(int $userid, string $tool, bool $write): bool` i `authorize_tool(int $userid, string $tool, bool $write, context $context, array $args): void`).
- **Trener w kursie** = `local/mcp4ccs:read` w kontekście kursu **oraz** możliwość wejścia do kursu: aktywny zapis albo `moodle/course:view`, i `can_access_course()`. Zawieszony lub zakończony zapis odbiera status, także gdy kurs wpuszcza gości. Administrator serwisu i posiadacz `local/mcp4ccs:fullmcp` w kontekście systemu mają status zawsze.
- **Trener ogólnie** (czy widzi listę narzędzi) = trener w co najmniej jednym kursie, osoba z `moodle/course:create` w co najmniej jednej kategorii, administrator albo `fullmcp`. Prawo tworzenia kursów nie daje dostępu do istniejących kursów.
- Jedno miejsce prawdy dla polityki, `content_access` i `whoami`: `classes/local/trainer_access.php`, z cache na czas żądania.
- Trener widzi narzędzia `local_mcp` i `mcp4ccs_*`, odczytu i zapisu, oprócz narzędzi ukrytych (lista domyślna i ustawienia `hiddentools_extra`, `hiddentools_shown`) (administracyjne; wywołanie → `permission_denied`). Administrator i `fullmcp` widzą wszystkie. `authorize_tool()` odrzuca wywołanie dotyczące kursu, w którym nie jest trenerem, dla narzędzi każdej wtyczki. Kurs wynika z kontekstu wywołania (kurs, moduł, blok) i z argumentów `courseid`, `cmid`, `cmids`, `contextid` (także z przedrostkiem, np. `sourcecmid`).
- Kontekst systemu, kategorii i użytkownika: bez dodatkowej blokady, decydują uprawnienia Moodle sprawdzane przez `local_mcp`.
- Konsultantów zapisujemy na kurs z rolą prowadzącego. Rola w kategorii nie jest osobno wspierana: samo `local/mcp4ccs:read` w kategorii nie czyni trenerem (osoba z `moodle/course:view` w kategorii spełnia warunek wejścia do kursu).
- Pozostali (studenci): `tools/list` zawiera tylko `mcp4ccs_whoami`, każde inne narzędzie → `permission_denied`.
- Narzędzie publiczne rozpoznawane po providerze, nie po prefiksie nazwy.
- Polityka defensywna: błąd sprawdzania nie blokuje administratora ani posiadacza `fullmcp`; pozostali są wtedy traktowani jak studenci.
 
## 6. Ustawienia i diagnostyka
 
`settings.php`:
- Ścieżka `pdftotext`, maks. rozmiar pliku, timeout ekstrakcji.
- `hiddentools_extra` i `hiddentools_shown` (od 0.6.0, zastępują `hiddentools`): ukryte = (lista domyślna z `classes/local/hidden_tools.php` ∪ dodatkowe) − wyjątki. Lista domyślna działa zawsze i zmienia się z wtyczką.
- Czy udostępniać transkrypcję, gdy w supervideo wyłączono `transcriptenabled` (domyślnie: nie).
 
**Kontrola zdrowia narzędzi (M14, 0.8.0):** `mcp4ccs_whoami` zwraca trenerowi `tools_health`. Zawiera:
- `status`: `ok` albo `missing_tools`;
- `expected`: oczekiwane narzędzia mcp4ccs, czyli wszystkie z `provider::READ_TOOLS` i `WRITE_TOOLS`, a `mcp4ccs_supervideo_create` tylko z `mod_supervideo`;
- `expected_count` i `registered_count`;
- `missing`: dla każdego brakującego narzędzia nazwę, klasę wyjątku i komunikat do 200 znaków bez ścieżek plików.

Jak działa:
- Zarejestrowane narzędzia to nazwy z `local_mcp\read\registry::get_tools()` i `local_mcp\write\registry::get_tools()` w tym samym żądaniu. Sprawdzenie widzi więc to samo co konektor, także w żądaniu WWW, gdzie w M12 brakowało biblioteki.
- Brakujące narzędzie jest budowane ponownie, żeby poznać błąd. Gdy zbuduje się bez błędu, komunikat wskazuje na konflikt nazwy lub brak obsługi w `local_mcp` (`tool_provider_failed` w logu serwera).
- Dostawca buduje każde narzędzie osobno (`tool_health::build()`), więc jedno zepsute narzędzie nie usuwa pozostałych.
- Uczestnik bez statusu trenera nie dostaje tego pola.

Strona diagnostyczna (admin): dostępność `pdftotext`, wersja `local_mcp`, wykryte integracje (supervideo z informacją, czy obsługuje transkrypcje Vimeo), stan cache ekstrakcji, lista narzędzi widocznych dla przykładowego studenta.
 
Privacy API: plugin nie przechowuje danych osobowych (cache ekstrakcji to treść plików) — `null_provider` z uzasadnieniem, chyba że w trakcie implementacji pojawią się dane użytkownika.
 
## 7. Testy
 
PHPUnit:
- Każde narzędzie: brak dostępu bez `readcontent`, brak dostępu do ukrytej aktywności i aktywności z niespełnionym ograniczeniem, poprawne stronicowanie.
- Ekstraktory (fixtures PDF/DOCX/PPTX w `tests/fixtures`), cache po `contenthash`, status `needs_ocr`.
- Filtr odpowiedzi H5P (fixtures dla QuestionSet, MultiChoice, Blanks).
- `vtt_parser` (w tym prawdziwy plik VTT z TurboScribe jako `tests/fixtures/turboscribe_sample.vtt`).
- Adapter supervideo: ścieżka plikowa, zewnętrzna, `transcriptenabled = 0`, aktywność bez ścieżek; testy pomijane (`markTestSkipped`), gdy supervideo nie jest zainstalowany.
- Polityka dostępu: student widzi tylko `mcp4ccs_whoami`; trener (także bez prawa edycji) widzi pełny zestaw; trener w kursie X nie czyta kursu Y, w którym jest studentem.
 
Test ręczny (checklista w `TESTING.md`): konto testowego trenera podłączone do Claude jako konektor `https://px24.pl/local/mcp/server.php` na stagingu (px24.pl = staging, `/opt/px24/dev503`); pytania o treść kursu, plik PDF, H5P, nagranie.
 
## 8. Etapy
 
**M0 — weryfikacja (krótko)**: na stagingu 5.3 z `local_mcp` 1.4.17+ sprawdź, że minimalny provider z jednym narzędziem pojawia się w `tools/list` i respektuje uprawnienia. Notatka `docs/m0.md`.
 
**M1**: `mcp4ccs_course_outline`, `mcp4ccs_file_list` / `mcp4ccs_file_read` z cache i zadaniem zaplanowanym, polityka dostępu (sekcja 5).
 
**M2**: `mcp4ccs_recording_read` (adapter supervideo), `mcp4ccs_h5p_read`, `mcp4ccs_data_*`, `mcp4ccs_glossary_read`, `mcp4ccs_wiki_*`.
 
**M3 — hardening**: ustawienia, diagnostyka, Privacy API, `phpcs` bez błędów, pełne testy.
 
**M4 — etap 2**: adapter `mod_lessonvideo` i `local_video_bridge`, narzędzie dla `mod_lesson` (strony treści bez odpowiedzi).
 
## 9. Poza zakresem
 
Interaktywna transkrypcja pod wideo (robimy w `mod_supervideo`), SCORM, Workshop, treść pytań quizu, OCR skanów, automatyczna transkrypcja audio (robimy ją w TurboScribe), zmiany w interfejsie dla uczestników.
 
## 10. Otwarte kwestie do potwierdzenia z właścicielem
 
1. Przykładowy plik VTT z TurboScribe (do testów parsera).
2. Kto jest „ograniczonym użytkownikiem”: nieaktualne od 2026-12-17 (sekcja 5).
3. Czy udostępniać AI transkrypcje, które trener ukrył w aktywności (domyślnie nie).
 

### 4.0.5 DeepEngage (M16, M17)

- **Wymagana wersja modułu**: `mod_deepengage` 0.1.2 (2026121800) — wstrzymuje przypomnienia, gdy aktywność albo jej sekcja jest ukryta lub sekcja niedostępna, a licznik pierwszego przypomnienia liczy od chwili, gdy aktywność staje się widoczna i dostępna (z dokładnością do godziny, odstęp zadania). `local\deepengage::available()`: katalog modułu, wersja w bazie (`get_config('mod_deepengage', 'version')`) ≥ 2026121800 i `modules.visible` = 1. Na starszej wersji oba narzędzia znikają, a `tools_health` je pomija (status `ok`).
- **`mcp4ccs_deepengage_templates`**: szablony są globalne (`deepengage_templates`); kurs wyznacza język (`course.lang`, inaczej język serwisu). Pasuje szablon bez języka, w tym samym języku albo w tym samym języku bazowym (`pl` i `pl_wp`). Gdy żaden nie pasuje, zwracane są wszystkie z `language_fallback: true` i `note`. Status trenera w kursie jak w innych narzędziach (`content_access::require_course`). Do 200 szablonów (`truncated`).
- **`mcp4ccs_deepengage_create`**: na bazie `activity_create_tool` z dwoma nowymi punktami rozszerzeń: `section_by_name()` (sekcja po `section_name`, bez względu na wielkość liter; brak albo kilka pasujących → `invalid_params` z listą) i `fixed_visibility()` (bez parametru `visible`, zawsze ukryta). Liczniki `{value, unit}` w pełnych godzinach lub dniach, 1 h – 365 dni, domyślnie jak formularz (3 dni, 7 dni, 1 dzień). Szablony po `id` albo dokładnym `subject` (wszystkie języki); niejednoznaczny temat → `invalid_params` z `matching_ids`; pusta lista, nieznany szablon albo powtórzony → `invalid_params`. Wyzwalacz zawsze `section_available`, `completionallactivities` = 1, pola standardowe (ukończenie, grupy) z domyślnych `prepare_new_moduleinfo_data()`. Wynik: `cmid`, `url`, `visible: false`, `note` z prośbą o sprawdzenie i odkrycie.
- **Podgląd**: `timers` przez `format_time()` (w języku trenera), `templates` (`id`, `subject`, `lang`), `stats_mode`, `enrolled_learners` (uczestnicy z `mod/deepengage:bereminded`, czyli ci, którzy dostaną stan), `note` po angielsku jak inne komunikaty narzędzi: „The activity will be created hidden. Reminders start only after it is unhidden (with its section visible and available): the first one {start_delay} after unhiding.”
- **`course_outline`**: przy `deepengage` zamiast `read_with` pole `content_note` = „E-mail reminders, no content to read.” (`course_outline::NO_CONTENT`).

### 4.0.6 Wiki jako baza wiedzy, język kursu (M18)

- **Konwencja stron metodyki**: jedna strona to jedno pojęcie albo jeden krok; tytuł to nazwa pojęcia; pierwszy akapit to 1–2 zdania streszczenia (z niego powstaje spis); powiązane strony linkowane przez `[[Tytuł]]`. Model najpierw czyta spis albo wyszukuje, potem czyta wybrane strony, nie całą wiki. Ten sam tekst (`wiki_list::METHOD`) jest w opisach `mcp4ccs_wiki_list` i `mcp4ccs_wiki_search`.
- **Markdown** (`local\markdown`): rdzeń Moodle ma tylko `markdown_to_html()`, więc konwerter HTML → Markdown jest własny (DOM, bez bibliotek): nagłówki, akapity, `br`, listy (zagnieżdżone, numerowane z `start`), pogrubienie, kursywa, tabele (pierwszy wiersz to nagłówek, `|` w komórce jako `\|`), linki zewnętrzne (`[tekst](url)`, `<url>`), obrazy jako tekst alternatywny; skrypty i style pomijane; reszta jako tekst. Wynik do czytania: znaki Markdown w tekście nie są escapowane.
- **Źródło treści**: Markdown powstaje ze **źródła** strony (bieżąca wersja w `wiki_versions`), nie z `cachedcontent`, bo wyrenderowana strona ma spis treści i odnośniki „[edytuj]”. Linki `[[Tytuł]]` w źródle są tekstem i przechodzą bez zmian; link HTML do `mod/wiki/view.php?pageid=N` widocznej strony tej wiki staje się `[[Tytuł|tekst]]`. Strony w formacie `creole`/`nwiki` są zwracane jako ich znaczniki (to już tekst). Format `html` w `wiki_read` działa jak dotąd: tekst z wyrenderowanej strony.
- **Spis** (`wiki_list`): streszczenie = pierwszy blok Markdownu, który nie jest nagłówkiem, linią ani tabelą, bez `**`, do 300 znaków (cięcie na spacji, `…`). Linki z `[[…]]` w Markdownie (część przed `|` i `#`), bez powtórzeń i bez linku do samej siebie, podzielone na istniejące (`links`, tytuł jak w wiki) i brakujące (`missing_links`); dopasowanie bez wielkości liter i polskich znaków. Linki liczone z treści, nie z `wiki_links`, bo `mod_wiki` odświeża `wiki_links` dopiero przy renderowaniu strony. `length` = liczba znaków Markdownu (tyle zwróci `wiki_read`). Stronicowanie po stronach całej listy (podwiki w kolejności, strony po tytule): `total_pages`, `offset`, `next_offset`; podwiki mają `page_count`. Bieżące wersje stron jednej odpowiedzi jednym zapytaniem.
- **Wyszukiwanie** (`wiki_search`): bez nowych tabel i indeksu. Słowa zapytania: litery i cyfry, do 10. Porównanie po `fold()` (małe litery, litery łacińskie bez znaków diakrytycznych, każdy znak zostaje jednym znakiem, więc pozycje się zgadzają) jako podciąg: „proces” znajduje „Procesu”, „lacznik” znajduje „łącznik”. Najpierw strony ze wszystkimi słowami (`match: all`); gdy takich nie ma, strony z którymkolwiek (`match: any`). Kolejność: trafienie w tytule, liczba trafień, tytuł. Fragment ok. 200 znaków wokół pierwszego trafienia w treści (`…` na brzegach), przy trafieniu tylko w tytule początek strony. **Limit**: przeszukiwane jest do 500 stron na wywołanie (`pages_searched`, `pages_not_searched`); każda strona to konwersja HTML → Markdown w PHP, więc koszt rośnie liniowo z sumą długości stron. Pomiar na px24 (M18): 500 stron po ok. 3 700 znaków HTML (1,5 mln znaków Markdownu) to 0,23 s konwersji i dopasowania, plus jedno zapytanie o wersje stron. Wiki rzędu tysięcy stron wymagałaby indeksu (np. wyszukiwarki globalnej Moodle).
- **Odczyt** (`wiki_read`): `pageid` (jedna strona, stronicowanie `offset`/`limit`, limit do 30 000) albo `pages` (do 10 tytułów lub `pageid`; tytuł dokładny bez wielkości liter i polskich znaków, wśród widocznych stron; ten sam tytuł w kilku podwiki → `invalid_params` z prośbą o `groupid`). Błąd jednej pozycji (`not_found`, także dla strony niedostępnej) nie zatrzymuje pozostałych. Łącznie do 30 000 znaków: strona, która się nie mieści po innych, trafia do `not_returned` (z `note`); pierwsza strona dłuższa niż limit jest ucięta (`truncated`, `next_offset` do dalszego czytania przez `pageid`). Każda strona ma `version`; `include_html` albo `format: html` dodaje `source_format` i `html`.
- **Zapis z Markdownu** (`wiki_save_page`, `content_format: markdown`): `markdown_to_html()` z rdzenia, potem to samo czyszczenie co dla HTML. `[[Tytuł]]` nie jest składnią Markdownu, więc zostaje w HTML i `mod_wiki` zamienia go na link przy renderowaniu, jak wpisany w edytorze (test: link do `view.php?pageid=` i wpis w `wiki_links`). Podgląd pokazuje początek Markdownu (`content_format`, `new_content_start`). Kontrola wersji bez zmian.
- **`course_outline`**: przy wiki `read_with.hint` wskazuje `mcp4ccs_wiki_search` i `mcp4ccs_wiki_read` (`course_outline::READ_HINTS`).
- **Język kursu** (`course_create`, parametr `lang`): bez `lang` wymuszony `pl`, jeśli pakiet jest zainstalowany (`get_list_of_translations()`) i twórca będzie mógł wymusić język (`guess_if_creator_will_have_course_capability('moodle/course:setforcedlanguage')`, jak formularz kursu). W przeciwnym razie domyślna wartość serwisu (`moodlecourse/lang`) i `lang_note` w podglądzie i wyniku. `lang` spoza zainstalowanych → `invalid_params` z listą; `lang` bez uprawnienia → `permission_denied`; pusty tekst = bez wymuszonego języka. Podgląd i wynik: `lang` jako „Polski (pl)” albo „not forced”.

## 11. Wskazówki dla skilli

Skill to instrukcja po stronie klienta (np. „zbuduj moduł kursu CCS”). Ta sekcja opisuje, jak skill ma używać mcp4ccs, żeby trener potwierdzał świadomie, a kurs był sprawdzony.

1. **Zacznij od `mcp4ccs_whoami`.**
   - Konto, kursy z `is_trainer_here=true`, kategorie do tworzenia kursów.
   - `tools_health.status` = `ok`. Inaczej zgłoś trenerowi brakujące narzędzia i nie obchodź ich innymi.
2. **Kurs podawaj przez `shortname`** dokładnie tak, jak napisał trener. Każdy wynik zawiera `course` (`id`, `shortname`, `fullname`): sprawdź, że to ten kurs.
3. **Najpierw rozmowa, potem zapis.** Przygotuj z trenerem w rozmowie całą treść (nazwy, opisy, kryteria rubryki, pola Bazy, strony wiki) i listę kroków z narzędziami. Trener zatwierdza listę w rozmowie, zanim cokolwiek trafi do Moodle.
4. **Zapis krok po kroku przez `workflow_sequence`** (oficjalny mechanizm `local_mcp`):
   - `action=start` z `courseid` i listą `{title, tool}`;
   - dla każdego kroku: wywołanie narzędzia z `workflow_id` i `workflow_step`, pokazanie podglądu, potwierdzenie trenera, ponowne wywołanie z `confirmation_token`;
   - przejście dalej przez `action=next`.
   - Każdy zapis ma własny podgląd i własne potwierdzenie, nie łącz ich.
5. **Sprawdzaj stan po każdym kroku i na końcu** narzędziami odczytu:
   - `mcp4ccs_course_outline` (sekcje, aktywności, ukończenie);
   - `mcp4ccs_file_list`;
   - `mcp4ccs_data_list`;
   - `mcp4ccs_wiki_list`, `mcp4ccs_wiki_search` i `mcp4ccs_wiki_read`;
   - `mcp4ccs_grading_queue`.
   - Brak elementu albo błąd zatrzymuje sekwencję; nie ponawiaj zapisu bez nowego podglądu.
6. **Narzędzie mcp4ccs tam, gdzie jest odpowiednik, `local_mcp` dla reszty:**

| Zadanie | Narzędzie |
|---|---|
| Nowy kurs (z zapisem autora) | `mcp4ccs_course_create` (nie `create_course`) |
| Rubryka i ocena rubryką | `mcp4ccs_rubric_create`, `mcp4ccs_rubric_grade`, kolejka `mcp4ccs_grading_queue` |
| Folder z plikami (do kilku MB) | `mcp4ccs_folder_create` |
| Nagranie Vimeo/YouTube | `mcp4ccs_supervideo_create` |
| Baza danych i wpisy | `mcp4ccs_data_create`, `mcp4ccs_data_add_entry` |
| Wiki i strony | `mcp4ccs_wiki_create`, `mcp4ccs_wiki_save_page` (nowe strony najlepiej w Markdownie, `content_format: markdown`; przy edycji najpierw `mcp4ccs_wiki_read` dla `version`) |
| Wiedza z wiki (metodyka) | `mcp4ccs_wiki_list` (spis ze streszczeniami) albo `mcp4ccs_wiki_search`, potem `mcp4ccs_wiki_read` z `pages` (do 10 stron w Markdownie) |
| Odczyt lekcji, SCORM, H5P | `mcp4ccs_lesson_read` (cała lekcja jednym wywołaniem; `lesson_get_page` z `local_mcp` tylko dla pojedynczej strony), `mcp4ccs_scorm_read`, `mcp4ccs_h5p_read`; narzędzie wskazuje `read_with` w `mcp4ccs_course_outline` |
| Warunki ukończenia kursu | `mcp4ccs_course_completion_set` |
| Przypomnienia DeepEngage | szablony `mcp4ccs_deepengage_templates`, potem `mcp4ccs_deepengage_create` **na końcu budowy sekcji** (po aktywnościach z ukończeniem). Aktywność powstaje ukryta; odkryj ją (`show_activity` z `local_mcp` albo w przeglądarce) dopiero po sprawdzeniu ustawień z trenerem, bo wtedy rusza licznik przypomnień |
| Zadanie, strona, etykieta, quiz, forum, sekcja | `assign_create_activity`, `page_create_activity`, `label_create_activity`, narzędzia quizu i forum, `create_section` z `local_mcp` |
| Ukończenie aktywności, ograniczenia, grupy | `set_activity_completion`, `set_activity_restrictions`, narzędzia grup z `local_mcp` |
| Osoba do zapisu, zapis | `mcp4ccs_user_find`, potem `enrol_user` |

7. **Wiki jako baza wiedzy:** jedna strona na pojęcie lub krok, tytuł = nazwa pojęcia, pierwszy akapit = 1–2 zdania streszczenia, powiązania przez `[[Tytuł]]` (4.0.6). Odpowiadając na pytanie, skill czyta spis albo wyszukuje, potem tylko potrzebne strony.
8. **Wiki w kursie z trybem grup:** najpierw `mcp4ccs_wiki_create` bez `firstpagecontent`, potem `mcp4ccs_wiki_save_page` z `groupid` dla każdej grupy, jako osobne kroki sekwencji.

Przykład sekwencji „zadanie z rubryką i ukończeniem” w kursie `SBX-M10`. `courseid` w `workflow_sequence` pochodzi z wyniku `mcp4ccs_whoami` albo `mcp4ccs_course_outline`:

```json
{"action": "start", "courseid": 8, "items": [
  {"title": "Zadanie «Plan konta» (100 pkt)", "tool": "assign_create_activity"},
  {"title": "Rubryka: Cel, Kroki", "tool": "mcp4ccs_rubric_create"},
  {"title": "Ukończenie zadania po ocenie", "tool": "set_activity_completion"},
  {"title": "Zadanie w warunkach ukończenia kursu", "tool": "mcp4ccs_course_completion_set"}
]}
```

Krok 2 używa `cmid` z wyniku kroku 1. Krok 4 podaje wszystkie aktywności wymagane do ukończenia, bo narzędzie zastępuje listę aktywności. Obecne warunki skill odczytuje wcześniej (`mcp4ccs_course_outline`).

## Decyzje

- **M0** — `$plugin->requires = 2026100500` (Moodle 5.3 wg `version.php` instancji dev). Tymczasowe narzędzie `mcp4ccs_probe` tylko do weryfikacji M0; do usunięcia w M1.
- **M0** — specyfikacja zostaje w `docs/SPEC-local_mcp4ccs.md`; CLAUDE.md poprawiony.
- **Sekcja 10, pkt 1** — plik VTT z TurboScribe dostarczony: `tests/fixtures/turboscribe_sample.vtt`.
- **Sekcja 10, pkt 2** (nieaktualne od 2026-12-17, zob. koniec sekcji) — „ograniczony użytkownik” wg reguły domyślnej z sekcji 5 (nie admin, brak `fullmcp` w systemie, brak `moodle/course:update` w żadnym kursie). Bez listy ról.
- **Sekcja 10, pkt 3** — transkrypcji ukrytych przez trenera (`transcriptenabled = 0`) nie udostępniamy AI.
- **Copyright** — „2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}”.
- **M1, polityka** (biała lista usunięta 2026-12-17; rozpoznawanie po providerze obowiązuje) — narzędzia własne rozpoznawane po providerze (`access_policy::own_tools()`), nie po prefiksie `mcp4ccs_`: inna wtyczka nie odsłoni uczestnikom narzędzia samą nazwą. Wywołanie ukrytego narzędzia → `permission_denied` także dla narzędzi READ spoza białej listy (nie tylko WRITE).
- **M1, polityka defensywna** (zachowana; od 2026-12-17 sprawdzane jest `local/mcp4ccs:read`, nie `moodle/course:update`) — błąd sprawdzania admina lub `fullmcp` = „nie”; błąd sprawdzania `moodle/course:update` = użytkownik ograniczony. Admin i posiadacz `fullmcp` nie są więc blokowani przez błąd sprawdzania kursów; reszta „fail closed”. Decyzja keszowana w cache żądania (MUC `MODE_REQUEST`).
- **M1, konsekwencja reguły z sekcji 5** (nieaktualne od 2026-12-17, zob. koniec sekcji) — rola „Prowadzący bez praw edycji” (`teacher`) nie ma `moodle/course:update`, więc jest ograniczona.
- **M1, ustawienia** — `settings.php` powstał w M1 (biała lista, `pdftotext`, limit rozmiaru, timeout), bo polityka i ekstrakcja ich wymagają. Diagnostyka i ustawienie transkrypcji — M2/M3.
- **M1, `course_outline`** — stronicowanie po sekcjach (`offset`/`limit`, domyślnie 50). Aktywności z niespełnionym ograniczeniem widoczne jako `available: false` z opisem warunku, bez treści. Podpowiedź `read_with` tylko dla istniejących narzędzi (page, book, forum, assign, resource/folder). Podsekcje (`mod_subsection`) zagnieżdżone w aktywności.
- **M1, `file_list`** — dokładnie jeden z `courseid`/`cmid` (sprawdzane w `resolve_context`, bez `oneOf` w schemacie — klienci MCP odrzucają `oneOf` na najwyższym poziomie). Stronicowanie `offset`/`limit` (domyślnie 100). Ukryte rozdziały książki i załączniki zadania przed datą udostępnienia (gdy „zawsze pokazuj opis” wyłączone) są pomijane.
- **M1, ekstrakcja — statusy** — oprócz `ok`, `no_text`, `needs_ocr`: `too_large` (nie keszowany), `error` (keszowany, ponawiany po 24 h), w liście plików także `pending` (obsługiwany, jeszcze nie wyodrębniony). Typy nieobsługiwane → `no_text`. DOCX bez znaczników stron (liczba stron z `docProps/app.xml`); XLSX ze znacznikami `[Sheet nazwa]`.
- **M1, kodowanie** — pliki tekstowe nie w UTF-8 traktowane jako Windows-1250.
- **M1, `fileid`** — base64url(JSON krotki) + HMAC-SHA256; ładunek jest czytelny (podpisany, nie szyfrowany). Sekret w `local_mcp4ccs/fileidsecret`, tworzony przy pierwszym użyciu. Fałszywy lub obcy obszar → `not_found`.
- **M1, uruchamianie `pdftotext`** — `proc_open` z tablicą argumentów (bez `\core\process`, którego nie ma w 5.3; `symfony/process` jest tylko w zależnościach dev).
- **Staging** — `https://px24.pl` (`/opt/px24/dev503`); sekcja 7 zaktualizowana.
- **Prowadzący bez prawa edycji** (nieaktualne od 2026-12-17, zob. koniec sekcji) — pozostaje ograniczony (decyzja właściciela). Pełny dostęp MCP nadaje się przez rolę systemową z `local/mcp4ccs:fullmcp` (przypisaną w kontekście systemu); przypisanie w kursie nie działa, bo polityka sprawdza tę capability tylko w kontekście systemu.
- **Kodowanie plików tekstowych** — UTF-8 (główne); UTF-16 LE/BE rozpoznawane po BOM; w pozostałych przypadkach nie-UTF-8 → Windows-1250.
- **`read_with` w `course_outline`** (nieaktualne od 2026-12-17, zob. koniec sekcji) — dla użytkowników ograniczonych wskazuje tylko narzędzia, które widzą wg polityki; dla nieograniczonych bez zmian.
- **M2, `recording_read` / supervideo** — adapter używa wyłącznie API supervideo 3.4.3: `caption\repository::playback()` (lista ścieżek — zwraca je tylko dla źródeł upload/link), `caption\repository::file()` (zwalidowany VTT ścieżki plikowej), `util\marker_util::parse()` (znaczniki). Vimeo i inne źródła → `no_transcript` bez błędu; po PR do supervideo zadziała bez zmian w tej wtyczce, jeśli `playback()` zacznie zwracać ścieżki dla Vimeo. `transcriptenabled = 0` → `transcript_disabled` (tytuł, intro, znaczniki, bez ścieżek i tekstu). Ustawienia „udostępniaj mimo wyłączenia” nie dodajemy (decyzja właściciela: nie udostępniamy). Nieznany `track` → `invalid_params`.
- **M2, `h5p_read`** — wejście: `cmid` (H5P activity, Page, Book) + `embed` (indeks z listy `embeds`). Strona/książka z jednym osadzeniem czytana od razu, z wieloma → `choose_embed`. Rozwiązywane są tylko pliki z obszaru samej aktywności oraz banku treści w kontekście kursu lub kontekstach nadrzędnych; inne → `readable: false`. Filtr odpowiedzi: usuwane klucze `correct`, `isCorrect`, `correctAnswer(s)`, `tipsAndFeedback`, `feedback`, `chosenFeedback`, `notChosenFeedback`, `solution`, `solutionText`, `sampleSolution`, `keywords`, `correctElements`; `*odpowiedź*` w Blanks/DragText → `____`, w MarkTheWords gwiazdki usuwane; odpowiedzi w SingleChoiceSet i Summary sortowane (tam pierwsza = poprawna). Pomijane teksty interfejsu (`l10n`, `UI`, `texts`, `endGame`, `behaviour` itd.). `include_answers`: H5P activity — `mod/h5pactivity:reviewattempts` w aktywności; osadzenia — ta sama capability w kontekście kursu.
- **M2, `data_*`** — wewnętrzne funkcje `mod_data` zamiast zewnętrznych (zewnętrzne zwracają imię i nazwisko autora): `data_search_entries()` (zatwierdzanie, tryb grupowy, wymagane wpisy), `data_can_view_record()` + `data_get_entries_left_to_view()` dla pojedynczego wpisu, `data_get_time_availability_status()` (dostępność `timeavailablefrom/to`; `timeviewfrom/to` to „tylko do odczytu” i nie ukrywa wpisów — tak jak w API zewnętrznym). Pola plikowe → nazwa pliku, bez `fileid`. Stronicowanie: `offset` zaokrąglany w dół do wielokrotności `limit`.
- **M2, `glossary_read`** — tylko wpisy zatwierdzone (`approved = 1`), łącznie z eksportowanymi do głównego słownika (`sourceglossaryid`), alfabetycznie; wyszukiwanie po pojęciu, aliasie i definicji.
- **M2, `wiki_*`** — reguły `mod_wiki` (jak w jego API zewnętrznym): `wiki_get_visible_subwikis()`, `wiki_user_can_view()`, odświeżenie `cachedcontent`. W wiki indywidualnej `owner` = `self`/`other`, bez nazwisk.
- **M2, tekst z HTML** — wspólny `local\text::from_html()`: Moodle `html_to_text()` zamienia `<b>`, `<strong>`, `<th>` na WIELKIE LITERY; helper temu zapobiega. Dotyczy też narzędzi z M1 (`course_outline`, pliki HTML).

- **Warstwa External API (decyzja właściciela, 2026-12-16) — PORZUCONA 2026-12-17** — każde narzędzie ma być funkcją External API Moodle w `local_mcp4ccs` (`classes/external/`, `db/services.php`); `local_mcp` tylko udostępnia je przez cienki adapter. Zastępuje założenie z sekcji 4, że logika narzędzi żyje w klasach `local_mcp`. Szczegóły planu czekają na akceptację.
- **Odbiorcy (decyzja właściciela, 2026-12-16)** — wtyczka służy zespołowi (trenerzy, konsultanci, kuratorzy), nie studentom (zmiana względem sekcji 1). Uprawnienia, widoczność, ograniczenia dostępu i grupy wywołującego nadal obowiązują w każdej funkcji.
- **Tylko trenerzy i konsultanci (decyzja właściciela, 2026-12-17)** — konektor MCP służy do budowania kursów, oceniania i czytania treści; studenci z niego nie korzystają. Nowe uprawnienie `local/mcp4ccs:read` (kurs), polityka według sekcji 5, biała lista dla uczestników usunięta razem z ustawieniem `allowedtools`. Prowadzący bez prawa edycji jest trenerem. `readcontent` zostaje jako wyłącznik pojedynczej aktywności, z niezmienionymi archetypami.
- **Rezygnacja z External API (decyzja właściciela, 2026-12-17)** — narzędzia zostają providerami `local_mcp`. Z planu M5 zostają: `whoami`, ujednolicenie błędów, a w kolejnych krokach `lesson_read` i porządki H5P.
- **`whoami` bez `require_capability` (zatwierdzony wyjątek, 2026-12-17)** — narzędzie zwraca tylko dane własne wywołującego. `local_mcp` odrzuca pusty ciąg jako capability, dlatego narzędzie podaje `moodle/user:viewdetails` w kontekście własnego użytkownika, które `capability_guard` zawsze przepuszcza dla własnego konta.
- **Jednakowy błąd (2026-12-17)** — `data_read`, `wiki_read`, `file_read`: obiekt nieistniejący i niedostępny → `not_found` z tym samym komunikatem. `file_read` sprawdza dostęp już w `resolve_context()`, bo `local_mcp` odpowiedziałby wcześniej `permission_denied`. Użytkownik bez dostępu trenera dostaje zawsze `permission_denied`.
- **Dostęp per kurs (decyzja właściciela, 2026-12-17, M9)** — trener w kursie X, który w kursie Y jest studentem albo nikim, nie dostaje w Y żadnego narzędzia, także narzędzi `local_mcp`. Zawieszony zapis odbiera dostęp. Konsultanci są zapisywani na kurs z rolą prowadzącego.
- **`whoami`, kursy z nieaktywnym zapisem (M9)** — lista obejmuje aktywne zapisy oraz kursy, w których wywołujący ma `local/mcp4ccs:read`, ale zapis jest zawieszony lub zakończony (`has_read` = tak, `is_trainer_here` = nie). Zawieszonych zapisów studenta nie pokazujemy.
- **Pierwszy kurs trenera (decyzja właściciela, 2026-12-17, M10)** — `moodle/course:create` w dowolnej kategorii daje ogólny status trenera. W kursie nadal obowiązuje reguła z M9. Sprawdzane `has_capability()` dla wskazanego użytkownika w każdej kategorii, bo `core_course_category::make_categories_list()` działa tylko dla użytkownika bieżącego.
- **Własne tworzenie kursu (M10)** — `mcp4ccs_course_create` zamiast czekania na poprawkę `create_course` w `local_mcp`. Zapis autora odwzorowuje `course/edit.php` (`enrol_try_internal_enrol()` z `$CFG->creatornewroleid`). `create_course` zostaje widoczne; opis naszego narzędzia kieruje model do właściwego.
- **Ukryte narzędzia administracyjne (M10)** — ustawienie `hiddentools`. Domyślnie tylko narzędzia, których role `teacher`, `editingteacher` i `coursecreator` nigdy nie mogą użyć. `cohort_enrol_cohort` zostaje widoczne, bo `editingteacher` ma `enrol/cohort:config` w kursie. Ustawienie nie wymaga kroku w `db/upgrade.php`: Moodle zapisuje wartość domyślną po aktualizacji, a do tego czasu działa lista z kodu.
- **`create_course` i `bulk_create_courses` ukryte (decyzja właściciela, 2026-12-17, M11)** — oba nie zapisują autora; zastępuje je `mcp4ccs_course_create`. Zmiana dotyczy wartości domyślnej. Serwisy, w których `hiddentools` jest już zapisane, dopisują obie nazwy ręcznie (bez kroku upgrade: nie nadpisujemy decyzji administratora).
- **Ocena rubryką ścieżką przeglądarki (decyzja właściciela, M11)** — `assign::save_grade()`, nie zapis do tabel. `local_mcp` (`assign_apply_rubric_draft`) zostaje bez zmian; błąd zgłaszamy autorowi.
- **`rubric_grade`, `is_destructive()` zawsze prawda (M11)** — `local_mcp` pyta o tę flagę bez argumentów, więc narzędzie nie może jej uzależnić od uczestnika. Podgląd pokazuje `replaces_grade` (obecna ocena albo `null`).
- **`rubric_grade`, odmowy (M11)** — ocena zablokowana w dzienniku albo stan przepływu `readyforrelease`/`released` → `grade_locked` (najpierw zmień stan w Moodle); inna wersja pracy → `submission_changed` (409); niejednoznaczna wartość (id jednego poziomu = punkty innego) → `invalid_params` z prośbą o id. `workflowstate` sprawdzany względem stanów dozwolonych wywołującemu (`get_marking_workflow_states_for_current_user()`). Brak `feedback` zostawia obecny komentarz.
- **`grading_queue`, grupy (M11)** — bez sesji przeglądarki nie ma „wybranej grupy”, więc prowadzący bez `accessallgroups` widzi prace ze wszystkich swoich grup naraz. Do 100 prac na zadanie (`submissions_truncated`). Capability narzędzia: `local/mcp4ccs:read`; zadania filtrowane po `mod/assign:grade`.
- **Wyszukanie osoby (M10)** — tylko dokładne dopasowanie, bez listowania użytkowników serwisu. Wynik zawiera też role możliwe do nadania, bo `enrol_user` wymaga `roleid`, a żadne narzędzie widoczne dla trenera go nie podaje.
- **`course_outline`, quiz i lekcja (M10)** — podpowiedzi `get_quiz` i `lesson_get_navigation`. Przy lekcji tylko dla osób z `mod/lesson:edit`, bo tego wymaga narzędzie; prowadzący bez prawa edycji dostałby odmowę. Od M15 lekcja wskazuje `mcp4ccs_lesson_read`, bez tego wymogu.
- **`whoami`, `client_hint` (M10)** — klienci MCP zapamiętują listę narzędzi, dlatego odpowiedź przypomina o jej odświeżeniu, w języku użytkownika.
- **Nowa konstrukcja ukrywania (decyzja właściciela, 2026-12-18, M12)** — lista domyślna działa zawsze; `hiddentools_extra` dodaje, `hiddentools_shown` odsłania. Migracja w `db/upgrade.php` (2026121800) porównuje zapisane `hiddentools` z listą domyślną 0.4.0 (`DEFAULTS_040`): nadmiar → dodatkowe, brak → wyjątki; potem usuwa stare ustawienie. Nazwy dodane do listy domyślnej później (`create_course`, `bulk_create_courses`) nie trafiają do wyjątków. Ponowne uruchomienie niczego nie zmienia.
- **Grupy w kolejce (M12)** — każda praca ma `groups`: nazwy grup uczestnika widocznych dla oceniającego (grupy oddzielne bez `accessallgroups`: tylko własne grupy oceniającego; inaczej wszystkie grupy kursu z grupowania aktywności).
- **Kurs po nazwie skróconej (decyzja właściciela, 2026-12-18, M12)** — zob. 4.0.2. Gdy kilka kursów pasuje bez względu na wielkość liter, wygrywa dokładna pisownia; inaczej `permission_denied`.
- **Super Video, rozmiar odtwarzacza (M12)** — formularz ma domyślnie `playersize` = 1, czyli wartość spoza listy (przeglądarka wysłałaby pierwszą opcję, „PDF”). Narzędzie zapisuje `16x9`; dla Vimeo pole jest ukryte, dla YouTube Super Video i tak je nadpisuje.
- **Ukończenie kursu: sposób łączenia (M12)** — `aggregation` dotyczy kryteriów aktywności (`activity_aggregation` w formularzu). Ogólny sposób łączenia kryteriów kursu zostaje bez zmian.
- **Pliki jako Base64 (decyzja właściciela, 2026-12-18, M13)** — bez uploadu segmentowanego; opisy narzędzi z plikami podają limit „do kilku MB”.
- **Typy pól Bazy (decyzja właściciela, 2026-12-18, M13)** — zob. 4.0.3. Wpis z polem `file`, `picture` lub `latlong`: pole pomijane; gdy jest wymagane albo podano jego wartość → `invalid_params` z prośbą o wpis w przeglądarce.
- **Wiki: tryby i podwiki (decyzja właściciela, 2026-12-18, M13)** — zob. 4.0.3. `wiki_save_page` ma parametr `userid` tylko po to, by prośba o cudze podwiki indywidualne dostała jasną odmowę zamiast zapisu we własnym.
- **`wiki_create` w kursie z grupami (M13)** — gdy nowe aktywności kursu dostają tryb grup, każda grupa ma własną stronę startową, więc `firstpagecontent` → `invalid_params` z prośbą o `wiki_save_page` z `groupid`.
- **`wiki_read`: wersja i źródło HTML (M13)** — `version` jest potrzebna do `expected_version`; `include_html` zwraca źródło strony, żeby edycja nie gubiła formatowania (zwykły odczyt daje sam tekst).
- **Grupa bez `groupid` (M13)** — formularz używa grupy wybranej w sesji przeglądarki; przez MCP sesji nie ma, więc narzędzie bierze jedyną dostępną grupę albo prosi o wybór.
- **Decyzje właściciela po M13 (2026-12-18)** — wpisy trenera w Bazie od razu zatwierdzone, jak w przeglądarce; wiki w kursie z grupami: najpierw wiki bez treści, potem strona dla każdej grupy; pola plikowe, edycja i usuwanie wpisów, cudze podwiki i inne formaty wiki odłożone do zgłoszenia potrzeby; `version` i `include_html` w `wiki_read` zaakceptowane.
- **Kontrola zdrowia (M14)** — wariant z mcp4ccs, bo `local_mcp` nie zapisuje ani nie udostępnia wyniku rejestracji (tylko `error_log`). Dostawca buduje narzędzia pojedynczo, żeby jeden błąd nie usuwał wszystkich (jak w M12).
- **`workflow_sequence` widoczne (decyzja właściciela, 2026-12-18, M14)** — oficjalny sposób `local_mcp` na zmiany wieloetapowe; nie trafia na listę ukrytych.

- **`mcp4ccs_lesson_read` zamiast `local_mcp` (M15)** — `lesson_get_navigation` daje tytuły i przejścia liczbowe bez treści, `lesson_get_page` jedną stronę; cała lekcja to 1 + N wywołań, a przejścia trzeba tłumaczyć ręcznie. Oba wymagają `mod/lesson:edit`.
- **Lekcja z odpowiedziami (M15, odstępstwo od M4)** — M4 zakładał strony treści bez odpowiedzi. Od 2026-12-17 narzędzia są tylko dla trenerów (sekcja 5), a skill sprawdzający lekcję potrzebuje odpowiedzi i przejść, więc są zwracane z poprawnością.
- **SCORM bez cache ekstrakcji (M15)** — tekst z HTML jest szybki; cache plików (`local_mcp4ccs_extract`) jest kluczowany po `contenthash` jednego pliku, a paczka to wiele plików.
- **Decyzje właściciela po M15 (2026-12-18)** — tworzenia SCORM przez MCP nie robimy: trener i tak wgrywa ZIP w przeglądarce, a rozpakowanie dużej paczki grozi przekroczeniem czasu żądania. Paczek Articulate i iSpring (treść w JS) nie czytamy; treść przenosimy do H5P, Bazy danych lub innych aktywności Moodle. Odpowiedzi w `mcp4ccs_lesson_read` dostępne dla każdego trenera kursu.
- **DeepEngage dopiero od 0.1.2 (M17)** — narzędzia sprawdzają wersję modułu w bazie, nie w kodzie: po wgraniu kodu, a przed upgrade'em, narzędzia jeszcze nie działają. Ukrycie przy tworzeniu ma sens tylko z modułem, który ukrycie respektuje (M16: 0.1.1 wysyłał z ukrytych aktywności).
- **Wiki: Markdown ze źródła strony (M18)** — źródło (`wiki_versions`) zamiast `cachedcontent`, bo wyrenderowana strona ma spis treści i odnośniki „[edytuj]”, a `[[Tytuł]]` w źródle jest dokładnie tym, co wpisał autor. Strony `creole`/`nwiki` zwracane jako znaczniki.
- **Wiki: własny konwerter HTML → Markdown (M18)** — rdzeń nie ma tej konwersji, a bez decyzji właściciela nie dodajemy bibliotek. Zakres ograniczony do elementów z 4.0.6, z testem `markdown_test`.
- **Wiki: wyszukiwanie bez indeksu (M18)** — wiki CCS mają dziesiątki do kilkuset stron; limit 500 stron na wywołanie (4.0.6). Wyszukiwarka globalna Moodle nie jest włączona na każdym serwisie i nie zna podwiki.
- **`mcp4ccs_wiki_search` bez parametru kursu (M18, odstępstwo od polecenia)** — polecenie wymieniało „kurs, wiki (cmid)”; `cmid` jednoznacznie wyznacza kurs, a pozostałe narzędzia wiki też biorą tylko `cmid`.
- **`wiki_read`: pole `format` (M18, zmiana zgodności)** — `format` oznacza teraz format odpowiedzi (`markdown`/`html`); format źródła strony jest w `source_format` (wcześniej `format` przy `include_html`). Domyślny `text` jest teraz Markdownem.
- **Język kursu domyślnie `pl` (M18)** — jak formularz kursu: wymuszenie tylko z uprawnieniem `moodle/course:setforcedlanguage` w nowym kursie; bez niego (albo bez pakietu `pl`) kurs powstaje bez wymuszenia, z `lang_note`.
- **Wielkość liter nagłówków (M15)** — `text::from_html()` zamienia `h1`–`h6` na akapity, bo `html_to_text()` pisał nagłówki wielkimi literami. Dotyczy wszystkich narzędzi odczytu mcp4ccs.

## Decyzje odłożone

- **`mcp4ccs_plan`: jedno potwierdzenie na plan zmian (odłożone 2026-12-18, M14).** Ustalenia w `local_mcp` 1.4.17:
  - Ścieżka zapisu jest w prywatnej `mcp_server::call_tool()`: zakres, schemat i normalizacja tekstu, `resolve_context()`, `capability_guard`, polityki `authorize_tool()`, podgląd, token potwierdzenia, `execute()`, `local_mcp_audit`.
  - Token potwierdzenia jest jednorazowy i związany z użytkownikiem, surowym tokenem dostępu, narzędziem, skrótem argumentów, kontekstem i czasem `confirmationttl`. Narzędzie w `execute()` nie dostaje surowego tokenu.
  - Publiczne API dla rozszerzeń to tylko dostawcy narzędzi i polityki. Dokumentacja `local_mcp` mówi, że zmiany danych wymagają potwierdzenia.
  - Instrukcje serwera to stały tekst w prywatnej `discovery::instructions()`, z zasadą „do not batch confirmations”; rozszerzenie ich nie zmieni.
  - Dziennik przyjmuje tylko stałe pola; plan i jego kroki łączy jedynie wspólne `request_id`.

  Rozważone warianty:
  - **A.** Plan tylko z narzędzi mcp4ccs. Pokrywa za mało tego, czego potrzebuje skill budujący kurs.
  - **B.** Odtworzenie ścieżki `call_tool()` w mcp4ccs. Zastępuje potwierdzenia `local_mcp`.
  - **C.** Reflection do prywatnego `call_tool()`, które samo zatwierdza tokeny kroków. Obchodzi potwierdzenia.
  - **D.** Oficjalny punkt rozszerzeń w `local_mcp`.

  Wybrane D: zgłoszenie do autora `local_mcp` (punkt rozszerzeń dla zbiorczego potwierdzenia z pełnymi kontrolami każdego kroku i możliwość dopisania instrukcji serwera). Do tego czasu skille korzystają z `workflow_sequence` (sekcja 11). Narzędzi `mcp4ccs_assign_create` i `mcp4ccs_activity_completion_set` nie dodajemy.

- **DeepEngage (inwentaryzacja M15, decyzja Grzegorza)** — `mod_deepengage` 0.1.1 przypomina e-mailem o nieukończonych aktywnościach sekcji; nie ma treści do czytania przez AI (szablony e-maili są globalne, zarządza nimi administrator). Propozycja zakresu narzędzia zapisu w raporcie M15.
- **Wyzwalacz „poprzedni DeepEngage” (decyzja właściciela, M17)** — `mod_deepengage` 0.1.2 nie pokazuje w formularzu pól `start_trigger` i `start_deepengage` i zapisuje zawsze `section_available` (zadanie nigdy ich nie używało). Kolumny, napisy, kopia i przywracanie zostają. Opcja wraca, gdy ktoś o nią poprosi; `mcp4ccs_deepengage_create` nie ma parametru wyzwalacza.
