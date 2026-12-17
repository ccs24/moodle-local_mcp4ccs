# local_mcp4ccs
- Specyfikacja: docs/SPEC-local_mcp4ccs.md. Pracujemy etapami z sekcji 8; po każdym etapie stop i review.
- Moodle 5.3 w /opt/px24/dev503 (kod WWW w public/). Plugin: public/local/mcp4ccs.
- Wzorce w local_mcp: public/local/mcp/classes/extension, public/local/mcp/classes/read/tool_interface.php,
  public/local/mcp/tool/page (narzędzie odczytu), blok public/blocks/mcp nie jest zainstalowany - polityka dostępu wg SPEC sekcja 5.
- Testy: vendor/bin/phpunit --filter local_mcp4ccs (z /opt/px24/dev503). Skrypty CLI Moodle są w admin/cli/ (poza public/),
  PHPUnit w public/admin/tool/phpunit/cli/. Po zmianach w db/ lub version.php:
  sudo -u www-data php admin/cli/upgrade.php (uruchamia użytkownik - sudo wymaga hasła).
- PHPUnit po dodaniu wtyczki lub zmianie db/: php public/admin/tool/phpunit/cli/util.php --drop,
  potem php public/admin/tool/phpunit/cli/init.php (bez sudo; sam init nie przebudowuje bazy testowej).
- Behat pomijamy. Styl: phpcs --standard=moodle.
- Decyzje odbiegające od SPEC dopisuj do docs/SPEC-local_mcp4ccs.md (sekcja "Decyzje").
- Po zakończeniu każdego etapu zapisz raport do ~/mcp4ccs/<ETAP>-wyniki.md (np. M1-wyniki.md):
  co zrobione, zmienione pliki, wyniki testów, odstępstwa od SPEC, otwarte pytania, propozycja następnego kroku.
  Raport ma być po polsku i zwięzły.
- Każda zmiana `db/install.xml` (nowa tabela, pole, indeks) wymaga kroku w `db/upgrade.php` i podbicia wersji.
  Sprawdzenie: `sudo -u www-data php admin/cli/check_database_schema.php` bez błędów dla `local_mcp4ccs`.
