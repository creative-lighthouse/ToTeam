# Changelog

<!--
  Wird in der App angezeigt (Profilmenü → Versionsnummer). Nur größere, für
  Nutzerinnen und Nutzer sichtbare Änderungen — keine Bugfixes, Umbauten oder
  Technik. Neueste Version oben; die oberste Überschrift ist die Versionsnummer
  der App.

  Format:
    ## 1.1.0 – 15.01.2027        Version und Datum
    ### Neu                       optionale Abschnitte (z. B. Neu, Verbessert)
    - Eintrag, gern mit **Fettdruck** für den Namen der Funktion
    Freier Text ohne "-" wird als Absatz angezeigt.
-->

## 1.1.0 – 31.12.2026

### Neu
- **Zeitablauf**: ein neuer Seitentyp im Notizen-Totem für Abläufe über eine festgelegte Zeitspanne — oben die Zeitachse, darunter eine Zeile je Ebene (z. B. je Raum, wahlweise mit einem Raum verknüpft). Effekte setzt du als Punkte in die Zeit, mit Titel, Notiz und Farbe; ziehen geht am Strich, auch in eine andere Ebene.
- **Charakterverläufe**: Charaktere wandern als farbige Linie durch die Ebenen — ein Klick sagt „ab hier ist sie oder er in diesem Raum“. So ist auf einen Blick zu sehen, wer wann wo ist.
- **Skript und Zeitablauf zusammen**: Ordne einem Zeitablauf ein Skript zu, dann sind seine Charaktere die Rollen des Skripts — neue Rollen erscheinen von selbst, umbenannte heißen mit. Eigene Charaktere wie „Technik“ kannst du daneben weiter anlegen. Die Ansicht „Rollen“ gibt es im Zeitablauf immer — dort stehen seine Charaktere mit ihrem Verlauf, und bei zugeordnetem Skript genau die Rollenliste des Skripts samt Beschreibung und Besetzung.
- **Mehrere Verläufe und Bereiche im Zeitablauf**: Eine Rolle kann jetzt mehrere Linien haben, etwa Zuschauergruppen, die versetzt durch die Räume gehen — jeder Klick in eine freie Fläche legt einen neuen Verlauf an, Punkte setzt du auf der Linie selbst. Per Rechtsklick oder langem Drücken auf eine Linie machst du eine Strecke zum Bereich mit Beschriftung (z. B. „Pause“), duplizierst den Verlauf oder änderst den Stil der Rolle.
- **Rollen-Player im Zeitablauf**: Der Play-Knopf neben dem Namen einer Linie zeigt den Ablauf aus Sicht dieser Rolle — oben die Bilder der Ebene, in der sie gerade ist, dazu die passende Musik (beim Wechsel der Ebene wird übergeblendet), eingeblendete Punkte und eine eigene Zeitleiste zum Springen.
- **Zeitmarken im Skript**: Setz im Skript kleine Zeitmarken mitten in den Text — per Knopf, durch Tippen von „[1:30]“ oder im Takt, während die Musik des Zeitablaufs läuft (Alt + M). Der Rollen-Player zeigt dann den passenden Textabschnitt zum Mitsprechen, den eigenen Text hervorgehoben, mit der Zeit bis zum nächsten Abschnitt. Hat eine Rolle mehrere Durchläufe, kann eine Marke nur für einen davon gelten.
- **Den ganzen Ablauf abspielen**: Der Knopf „Ablauf“ oben links im Zeitablauf öffnet einen Player für alles zusammen — das Skript aller Rollen in der Reihenfolge der Zeit zum Mitlesen, die Effekte dazwischen und darunter die Verläufe aller Rollen mit einer gemeinsamen Nadel. Bei mehreren Durchläufen wechselst du mit den Pfeilen.
- **Musik und Bilder im Zeitablauf**: Beim Klick in eine Ebene wählst du jetzt zwischen Punkt, Verlauf, Musik und Bild. Musik liegt als Balken in ihrer echten Länge auf der Zeitachse und lässt sich direkt abspielen; Bilder gelten für eine Zeitspanne, die du an den Kanten ziehst. Die Dateien liegen im Bunny-Speicher eurer Organisation.

### Verbessert
- **Aus „Texte“ wird „Notizen“**: das Totem für Notizbücher, Dokumente, Skripte, Tabellen, Zeitabläufe, Boards und Sitzpläne hat einen neuen Namen und eine neue Adresse. Alte Links funktionieren weiter, deine Appbar und alle Rollen-Rechte bleiben wie sie sind.

## 1.0.0 – 28.12.2026

ToTeam ist erwachsen: Texte, Pläne und Tickets an einem Ort, und Organisationen lassen sich genau so einstellen, wie sie arbeiten.

### Neu
- **Texte**: das neue Totem für Dokumente, Notizbücher, Protokolle, Skripte und Tabellen — gemeinsam in Echtzeit bearbeiten, durchsuchen, exportieren und importieren (z. B. aus Notion), Seiten favorisieren und Notizbücher archivieren.
- **Kommentare, Sperren und Versionen** in Texten: Stellen kommentieren, Seiten für eine Zeit sperren und ältere Versionen mit hervorgehobenen Änderungen vergleichen.
- **Boards**: Whiteboards mit Karten, Formen, Verbindungen und Bildern, gemeinsam bearbeitbar.
- **Lagepläne als Boards**: mit Ebenen, Räumen, Markern, Kartenhintergrund und eigenen Ebenen je Event.
- **Sitzpläne & Tickets**: Säle zeichnen, Vorstellungen mit Preisklassen anbieten, Tickets online buchen lassen und beim Einlass per QR-Code abhaken.

### Verbessert
- **Rollen & Rechte**: neue Rollenverwaltung mit Schaltern, Suche und Erklärung zu jedem Recht; Rollen können einzelne Totems ausblenden.
- **Organisationseinstellungen**: Logo, Coverbild, Benutzername, Bio und die genutzten Totems an einer Stelle.
- **Terminfindung**: vor dem Festlegen fragt ToTeam noch einmal nach, und ein festgelegter Termin lässt sich über das Menü im Termin wieder in die Terminfindung zurückverwandeln — mit allen bisherigen Stimmen.
- **Texte aufgeräumt**: Seiten gehören jetzt immer in ein Notizbuch (ältere Seiten stehen unter „Legacy“), und ein Rechtsklick oder langes Drücken auf Notizbücher und Seiten öffnet ein Menü zum Exportieren, Sperren, Schließen oder Löschen. Auf dem Handy fährt der Seitenbaum über „Seiten“ als Leiste von links herein, und die Kopfzeile einer Seite hat zwei Zeilen, damit mehr vom Titel zu sehen ist.
- **Eigene Appbar**: mit Rechtsklick auf die Leiste oder in den Einstellungen bis zu fünf Totems in die Appbar ziehen — Dashboard und Mehr bleiben immer drin.
- **Neue Kopfzeile**: Benachrichtigungen links, Profilmenü oben rechts — und hier die Neuigkeiten zu jeder Version.
- **Einheitlicher bedienen**: Neues legst du überall mit „+ Neu“ an (gibt es mehrere Arten, fragt ToTeam nach), auf dem Handy mit dem runden Plus-Knopf unten rechts. Suchleisten, Aufklappbereiche, Lade- und Fehleranzeigen sehen überall gleich aus, und wenn etwas nicht lädt, gibt es „Erneut versuchen“.

## 0.4.0 – 10.11.2026

### Neu
- **Fotos**: Fotos je Event sammeln, Personen, Rollen, Räume und Schlagworte markieren, durchsuchen und als Diashow zeigen.
- **Räume in Lageplänen**: Räume als Flächen einzeichnen und auf Fotos markieren.

### Verbessert
- **Geld**: fällige Zahlungen und neue Ansichten für Kassen und Buchungen.

## 0.3.0 – 24.10.2026

### Neu
- **Events**: eigene Event-Seiten, die Termine, Karte, Pläne, Kassen und Skripte bündeln — mit Rollenbesetzung je Tag.
- **Feed**: Beiträge als Person oder Organisation, auch geplant oder mit Ablaufdatum, und Events direkt teilen.
- **Feedback**: Rückmeldungen zur Organisation sammeln, kommentieren und zu Aufgaben machen.
- **Dunkler Modus**.
- **Gäste**: Mitglieder ohne eigenes Konto anlegen, für die andere zu- oder absagen.

### Verbessert
- **Mitglieder einladen und entfernen** direkt in der Organisation.
- **Inventar**: Ausleihen für Events, Lagerorte und Sortieren per Drag & Drop.
- **Kalender-Abo** mit wählbaren Organisationen und Filtern.

## 0.2.0 – 27.09.2026

### Neu
- **Inventar**: Objekte und Räume verwalten und ausleihen.
- **Skripte**: Theaterskripte mit Rollen, Fokus- und Lernmodus.
- **Marketing**: festhalten, wo welche Plakate hängen und wer sie verteilt hat.
- **Verlauf**: Änderungen an Aufgaben, Terminen, Mahlzeiten und Buchungen nachvollziehen.
- **Feedback an die Entwickler**: Fehler melden und Wünsche einreichen.

### Verbessert
- **Geld**: Budgets mit Obergrenzen und Detailansichten.
- **Organisationen** selbst gründen; neue Startseite und neue Anmeldung.
- **Essen**: vegane und vegetarische Gerichte gekennzeichnet.
- **Bedienbarkeit**: flüssigere Übergänge und bessere Unterstützung für Tastatur und Screenreader.

## 0.1.6 – 15.07.2026

### Neu
- **Aufgaben**: Aufgaben mit Unteraufgaben, Verantwortlichen und Unterstützern.
- **Geld**: Kassen und Buchungen der Organisation.
- **Terminfindung**: Terminvorschläge zur Abstimmung stellen.
- **Bestellbare Gerichte**: bei Mahlzeiten angeben, wer was bestellt.

### Verbessert
- **Totems je Organisation**: jede Organisation wählt, welche Bereiche sie nutzt.
- **Termine**: Personen gezielt einladen; neu gestalteter Termin-Dialog.
- **Rollen & Rechte** komplett überarbeitet.

## 0.1.5 – 19.06.2026

Die komplett neu gebaute App: schneller, fürs Handy gemacht und als App installierbar.

### Neu
- **Endloser Kalender** mit neuer Termin-Ansicht.
- **Abwesenheiten** eintragen.
- **Bewerbungen** bei Organisationen und eine neue Registrierung.
- **Profile** mit Benutzernamen und Links, dazu Seiten für Organisationen.
- **Links & Downloads** der Organisation.

### Verbessert
- **Benachrichtigungen** neu gestaltet.
- **Mahlzeiten** direkt im Termin verwalten.

## 0.1.4 – 31.12.2025

### Neu
- **Organisationen**: mehrere Vereine in einer App, jeder sieht nur seine Inhalte.
- **Push-Benachrichtigungen** aufs Handy.
- **Lagepläne** mit Ebenen und Markern.

### Verbessert
- **Abgesagte Termine** werden als solche angezeigt.

## 0.1.3 – 06.11.2025

Die ersten Versionen von ToTeam.

### Neu
- **Kalender** mit Zu- und Absagen, auch als Abo im eigenen Kalender.
- **Essen**: Mahlzeiten planen und mitteilen, wer was mitbringt — mit Allergien im Blick.
- **Dashboard** mit den nächsten Terminen und offenen Mahlzeiten.
- **Mitteilungen** und **Kummerkasten**.
- **Profil** mit Allergien und Essensvorlieben.
- Als **App** auf dem Handy installierbar.
