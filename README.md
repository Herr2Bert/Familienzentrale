# Familienzentrale

Eine Web-App für die Familie in einer einzigen PHP-Datei: Kalender mit einer Spalte pro Person, Bringen und Holen, Einkaufsliste, Essensplan, Aufgaben, Packlisten und Google Kalender.

Hier liegt nur der Programmcode. Alle Einträge bleiben auf dem eigenen Server im Ordner `daten`.

## Einrichten

1. Die neueste Datei aus `versionen` als `index.php` auf einen Webspace mit PHP 8 legen.
2. Die Seite öffnen. Der Einrichtungscode steht dann am Server in `daten/einrichtungscode.php`.
3. Code eingeben und ein Familienpasswort festlegen.

## Update

In der App unter Einstellungen, Update. Sie prüft jede neue Version mit der Prüfsumme aus `version.json` und hebt die vorige auf.

## Ändern

Der Quelltext liegt in `quelle`. Mit `python3 veroeffentlichen.py 1.6 "Was ist neu"` entsteht eine neue Version (braucht Python mit Pillow und PHP).

Schrift: Familjen Grotesk, SIL Open Font License.
