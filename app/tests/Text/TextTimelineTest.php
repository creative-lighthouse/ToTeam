<?php

namespace App\Tests\Text;

use App\Skript\ScriptRole;
use App\Text\TextPage;
use App\Text\TextTimeline;

/**
 * Zeitablauf-Seiten: Format, Bereinigung, Suche, Rechte.
 */
class TextTimelineTest extends TextApiTestCase
{
    public function testCreateHasEmptyTimeline(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');

        $this->assertSame('timeline', $page['Content']['type']);
        $this->assertSame(TextTimeline::DEFAULT_DURATION, $page['Content']['duration']);
        $this->assertCount(1, $page['Content']['layers']);
        $this->assertSame([], $page['Content']['points']);
        $this->assertSame('timeline', $page['Icon']);
        // Die Räume der Organisation stehen für die Ebenen bereit
        $this->assertArrayHasKey('Rooms', $page['TypeData']);
    }

    public function testLayersCarryMusicAndImageClipsOfThePagesFiles(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $other = $this->createPage('Anderer Ablauf', 0, 'timeline');
        $audio = \App\Text\TextAudio::create([
            'PageID'   => $page['ID'],
            'Title'    => 'Theme',
            'Duration' => 184.5,
            // Lautstärkekurve vom Browser: bereinigt auf 0…100, Unbrauchbares wird verworfen
            'Peaks'    => \App\Text\TextAudio::cleanPeaks('[0, 12.6, 250, -5]'),
        ]);
        $this->assertNull(\App\Text\TextAudio::cleanPeaks('[1, "laut"]'));
        $this->assertNull(\App\Text\TextAudio::cleanPeaks('kein json'));
        $audio->write();
        $image = \App\Text\TextImage::create(['PageID' => $page['ID'], 'Width' => 800, 'Height' => 600]);
        $image->write();
        $foreign = \App\Text\TextImage::create(['PageID' => $other['ID']]);
        $foreign->write();

        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type'     => 'timeline',
            'duration' => 300,
            'layers'   => [['id' => 'l1', 'title' => 'Eingang'], ['id' => 'l2', 'title' => 'Labor']],
            'points'   => [['id' => 'p1', 'layerId' => 'l1', 'time' => 10, 'title' => 'Punkt daneben']],
            'clips'    => [
                ['id' => 'm1', 'layerId' => 'l1', 'kind' => 'audio', 'fileId' => $audio->ID, 'start' => 200, 'length' => 184.5, 'title' => 'Theme'],
                ['id' => 'm2', 'layerId' => 'l2', 'kind' => 'image', 'fileId' => $image->ID, 'start' => 280, 'length' => 60],
                ['id' => 'm3', 'layerId' => 'l2', 'kind' => 'image', 'fileId' => $foreign->ID, 'start' => 0, 'length' => 10], // Bild einer anderen Seite
                ['id' => 'm4', 'layerId' => 'l9', 'kind' => 'image', 'fileId' => $image->ID, 'start' => 0, 'length' => 10],   // Ebene gibt es nicht
                ['id' => 'm5', 'layerId' => 'l1', 'kind' => 'video', 'fileId' => $image->ID, 'start' => 0, 'length' => 10],   // unbekannte Art
                ['id' => 'm6', 'layerId' => 'l1', 'kind' => 'audio', 'fileId' => $audio->ID + 999, 'start' => 0, 'length' => 10],
            ],
        ]])['data']['page'];
        $content = $saved['Content'];

        // Clips liegen neben Punkten in derselben Ebene
        $this->assertSame(['p1'], array_column($content['points'], 'id'));
        $this->assertSame(['m1', 'm2'], array_column($content['clips'], 'id'));
        $this->assertSame(['audio', 'image'], array_column($content['clips'], 'kind'));
        // Musik behält die Länge ihrer Datei (auch über das Ende hinaus), ein Bild endet mit dem Ablauf
        $this->assertEquals(184.5, $content['clips'][0]['length']);
        $this->assertEquals(20, $content['clips'][1]['length']);

        // Die Dateien kommen mit der Seite (ohne Bunny-Speicher ohne URL)
        $this->assertSame('Theme', $saved['Audio'][$audio->ID]['title']);
        $this->assertSame([0, 13, 100, 0], $saved['Audio'][$audio->ID]['peaks']);
        $this->assertEquals(184.5, $saved['Audio'][$audio->ID]['duration']);
        $this->assertArrayHasKey($image->ID, $saved['Images']);

        // Hochladen ohne Speicher: 409 mit needsStorage
        $upload = $this->api($this->editor, 'POST', 'audio/' . $page['ID']);
        $this->assertTrue($upload['needsStorage'] ?? false);
    }

    public function testUnusedFilesMoveToTheArchiveAndBack(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $old = date('Y-m-d H:i:s', time() - 3600);
        $audio = \App\Text\TextAudio::create(['PageID' => $page['ID'], 'Title' => 'Theme', 'Duration' => 10, 'StoragePath' => 'text/1/2/aaa.mp3']);
        $audio->write();
        $image = \App\Text\TextImage::create(['PageID' => $page['ID'], 'StoragePath' => 'text/1/2/bbb.webp']);
        $image->write();
        $fresh = \App\Text\TextImage::create(['PageID' => $page['ID'], 'StoragePath' => 'text/1/2/ccc.png']);
        $fresh->write();
        // Schonfrist: nur frisch Hochgeladenes bleibt liegen
        \SilverStripe\ORM\DB::prepared_query('UPDATE "TextAudio" SET "Created" = ? WHERE "ID" = ?', [$old, $audio->ID]);
        \SilverStripe\ORM\DB::prepared_query('UPDATE "TextImage" SET "Created" = ? WHERE "ID" = ?', [$old, $image->ID]);

        $save = fn (array $clips) => $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type' => 'timeline', 'duration' => 300, 'layers' => [['id' => 'l1', 'title' => 'Eingang']], 'clips' => $clips,
        ]]);
        $musicClip = ['id' => 'm1', 'layerId' => 'l1', 'kind' => 'audio', 'fileId' => $audio->ID, 'start' => 0, 'length' => 10];
        $storage = new class (\App\Photos\PhotoStorageConfig::create()) extends \App\Photos\BunnyStorage {
            public array $moves = [];
            public array $missing = [];
            public function move(string $from, string $to, string $contentType): void
            {
                if (in_array($from, $this->missing, true)) {
                    throw new \RuntimeException('fehlt');
                }
                $this->moves[] = [$from, $to, $contentType];
            }
        };
        $run = fn () => \App\Text\TextFileArchive::run(TextPage::get()->byID($page['ID']), $storage);
        $today = date('Y-m-d');

        // Musik im Ablauf, das Bild nicht: nur das Bild zieht um, unter dem Datum von heute
        $save([$musicClip]);
        $result = $run();
        $this->assertSame(['archived' => 1, 'restored' => 0, 'failed' => 0, 'waiting' => true], $result);
        $this->assertSame([['text/1/2/bbb.webp', "archiv/$today/text/1/2/bbb.webp", 'image/webp']], $storage->moves);
        $this->assertSame("archiv/$today/text/1/2/bbb.webp", \App\Text\TextImage::get()->byID($image->ID)->StoragePath);
        $this->assertSame('text/1/2/ccc.png', \App\Text\TextImage::get()->byID($fresh->ID)->StoragePath);

        // Noch einmal: nichts mehr zu tun
        $storage->moves = [];
        $this->assertSame(0, $run()['archived']);
        $this->assertSame([], $storage->moves);

        // Musik entfernt, Bild wieder eingefügt: die Musik geht, das Bild kommt zurück
        $save([['id' => 'm2', 'layerId' => 'l1', 'kind' => 'image', 'fileId' => $image->ID, 'start' => 0, 'length' => 10]]);
        $result = $run();
        $this->assertSame(1, $result['archived']);
        $this->assertSame(1, $result['restored']);
        $this->assertSame("archiv/$today/text/1/2/aaa.mp3", \App\Text\TextAudio::get()->byID($audio->ID)->StoragePath);
        $this->assertSame('text/1/2/bbb.webp', \App\Text\TextImage::get()->byID($image->ID)->StoragePath);
        $this->assertContains(['text/1/2/aaa.mp3', "archiv/$today/text/1/2/aaa.mp3", 'audio/mpeg'], $storage->moves);

        // Im Archiv von Hand gelöscht und wieder gebraucht: der Datensatz bleibt, wie er ist
        $storage->missing = ["archiv/$today/text/1/2/aaa.mp3"];
        $save([$musicClip]);
        $this->assertSame(1, $run()['failed']);
        $this->assertSame("archiv/$today/text/1/2/aaa.mp3", \App\Text\TextAudio::get()->byID($audio->ID)->StoragePath);

        // Andere Seitentypen fasst das Archiv nicht an
        $document = $this->createPage('Notiz');
        $docImage = \App\Text\TextImage::create(['PageID' => $document['ID'], 'StoragePath' => 'text/1/3/ddd.png']);
        $docImage->write();
        \SilverStripe\ORM\DB::prepared_query('UPDATE "TextImage" SET "Created" = ? WHERE "ID" = ?', [$old, $docImage->ID]);
        $this->assertSame([], \App\Text\TextFileArchive::plan(TextPage::get()->byID($document['ID']))['archive']);

        // Der Job läuft auch ohne Speicher durch (dann ohne etwas zu verschieben), je Seite einer
        $job = new \App\Text\ArchiveTimelineFilesJob((int) $page['ID']);
        $job->setup();
        $job->process();
        $this->assertTrue($job->jobFinished());
        $this->assertNotSame($job->getSignature(), (new \App\Text\ArchiveTimelineFilesJob((int) $document['ID']))->getSignature());
    }

    public function testSaveSanitizes(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');

        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type'      => 'timeline',
            'duration'  => 300,
            'startTime' => '20:00',
            'startNote' => 'Nach erfolgter Freigabe',
            'endNote'   => 'Warte auf Freigabe',
            'layers'    => [
                ['id' => 'l1', 'title' => 'Eingang', 'color' => 'blue', 'roomId' => 7],
                ['id' => 'l1', 'title' => 'Labor', 'color' => 'knallbunt'],
                ['title' => 'Dorf', 'color' => 'purple'],
            ],
            'points'    => [
                ['id' => 'p1', 'layerId' => 'l1', 'time' => 150, 'title' => 'Wand umstellen'],
                ['id' => 'p2', 'layerId' => 'gibtsnicht', 'time' => 10, 'title' => 'fällt weg'],
                ['id' => 'p3', 'layerId' => 'l1', 'time' => 99999, 'title' => 'nach dem Ende', 'color' => 'red'],
                ['id' => 'p4', 'layerId' => 'l1', 'time' => 10, 'title' => 'Kiste wackelt', 'note' => 'per Knopf'],
            ],
        ]])['data']['page']['Content'];

        // Doppelte IDs werden eindeutig gemacht; Ebenen haben keine Farbe mehr
        $this->assertSame(['l1', 'l1_', 'l3'], array_column($saved['layers'], 'id'));
        $this->assertSame([], array_column($saved['layers'], 'color'));
        $this->assertSame(7, $saved['layers'][0]['roomId']);

        // Punkte ohne gültige Ebene fallen weg, Zeiten liegen im Ablauf, sortiert
        $this->assertSame(['p4', 'p1', 'p3'], array_column($saved['points'], 'id'));
        $this->assertSame([10, 150, 300], array_column($saved['points'], 'time'));
        $this->assertSame('default', $saved['points'][0]['color']);
        $this->assertSame('red', $saved['points'][2]['color']);
        $this->assertSame('per Knopf', $saved['points'][0]['note']);
        $this->assertSame('20:00', $saved['startTime']);

        // Suchtext: Ebenen, Titel und Notizen
        $plain = TextPage::get()->byID($page['ID'])->PlainText;
        $this->assertStringContainsString('Kiste wackelt', $plain);
        $this->assertStringContainsString('0:10', $plain);
        $this->assertStringContainsString('Eingang', $plain);
    }

    public function testCharacterWaypoints(): void
    {
        $timeline = TextTimeline::sanitize([
            'type'       => 'timeline',
            'duration'   => 300,
            'layers'     => [
                ['id' => 'l1', 'title' => 'Eingang'],
                ['id' => 'l2', 'title' => 'Labor'],
            ],
            'characters' => [
                [
                    'id'        => 'c1',
                    'title'     => 'Benito',
                    'color'     => 'blue',
                    'lineWidth' => 'thick',
                    'lineStyle' => 'dotted',
                    'waypoints' => [
                        ['time' => 60, 'layerId' => 'l2'],
                        ['time' => 0, 'layerId' => 'l1'],
                        ['time' => 120, 'layerId' => 'l2'],   // hält ihn bis dahin im Labor
                        ['time' => 180, 'layerId' => 'l9'],   // Ebene gibt es nicht
                        ['time' => 240, 'layerId' => 'l1'],
                        ['time' => 240, 'layerId' => 'l2'],   // gleiche Zeit: der spätere gewinnt
                        ['time' => 9999, 'layerId' => 'l1'],
                    ],
                ],
                ['title' => 'Ohne Weg', 'color' => 'nixda', 'lineWidth' => 'riesig'],
            ],
        ]);

        $this->assertSame(['c1', 'c2'], array_column($timeline['characters'], 'id'));
        $this->assertSame('default', $timeline['characters'][1]['color']);
        // Strichstärke und -art des Verlaufs: bekannte Schlüssel bleiben, sonst der Standard
        $this->assertSame(['thick', 'dotted'], [$timeline['characters'][0]['lineWidth'], $timeline['characters'][0]['lineStyle']]);
        $this->assertSame(['normal', 'solid'], [$timeline['characters'][1]['lineWidth'], $timeline['characters'][1]['lineStyle']]);
        $this->assertSame([], $timeline['characters'][1]['tracks']);
        // Die alte Form (Wegpunkte direkt am Charakter) wird zu einem Verlauf
        $this->assertSame(['t1'], array_column($timeline['characters'][0]['tracks'], 'id'));
        // Die Stützpunkte der Linie: sortiert, 180 fällt weg (Ebene gibt es nicht),
        // von den beiden bei 240 bleibt der spätere, 9999 rutscht ans Ende des Ablaufs.
        // 120 bleibt stehen, obwohl die Ebene dieselbe ist wie bei 60 — erst ab dort
        // läuft die Linie hinüber.
        $this->assertSame(
            [[0, 'l1'], [60, 'l2'], [120, 'l2'], [240, 'l2'], [300, 'l1']],
            array_map(fn ($w) => [$w['time'], $w['layerId']], $timeline['characters'][0]['tracks'][0]['waypoints'])
        );

        // Erneutes Bereinigen ändert nichts mehr
        $this->assertSame($timeline, TextTimeline::sanitize($timeline));

        // Charakternamen stehen in der Suche und im CSV
        $this->assertStringContainsString('Benito', TextTimeline::plainText($timeline));
        $rows = TextTimeline::toRows($timeline);
        $this->assertSame(['Zeit', 'Ebene', 'Charakter', 'Bereich'], $rows[2]);
        $this->assertSame(['0:00', 'Eingang', 'Benito', ''], $rows[3]);
    }

    public function testCharactersHaveSeveralTracksWithAreas(): void
    {
        $timeline = TextTimeline::sanitize([
            'type'     => 'timeline',
            'duration' => 300,
            'layers'   => [['id' => 'l1', 'title' => 'Eingang'], ['id' => 'l2', 'title' => 'Labor']],
            'characters' => [
                ['id' => 'c1', 'title' => 'Zuschauer', 'tracks' => [
                    ['id' => 't1', 'waypoints' => [
                        ['time' => 0, 'layerId' => 'l1'],
                        // Strecke bis zum nächsten Wegpunkt als beschrifteter Bereich
                        ['time' => 60, 'layerId' => 'l1', 'area' => true, 'label' => '  Pause  '],
                        ['time' => 120, 'layerId' => 'l2', 'label' => 'ohne Bereich kein Text'],
                    ]],
                    ['id' => 't1', 'startArea' => true, 'startLabel' => 'Pause', 'waypoints' => [['time' => 30, 'layerId' => 'l2', 'area' => true]]], // doppelte ID
                    ['id' => 't3', 'waypoints' => [['time' => 30, 'layerId' => 'l9']]],                  // nur unbekannte Ebene: fällt weg
                    'kaputt',
                ]],
                // IDs der Verläufe sind über den ganzen Ablauf eindeutig
                ['id' => 'c2', 'title' => 'Benito', 'tracks' => [['id' => 't1', 'waypoints' => [['time' => 0, 'layerId' => 'l1']]]]],
            ],
        ]);

        $tracks = $timeline['characters'][0]['tracks'];
        $this->assertSame(['t1', 't1_'], array_column($tracks, 'id'));
        $this->assertSame(['t1__'], array_column($timeline['characters'][1]['tracks'], 'id'));
        $this->assertSame(
            [
                ['time' => 0, 'layerId' => 'l1', 'area' => false, 'label' => ''],
                ['time' => 60, 'layerId' => 'l1', 'area' => true, 'label' => 'Pause'],
                ['time' => 120, 'layerId' => 'l2', 'area' => false, 'label' => ''],
            ],
            $tracks[0]['waypoints']
        );
        $this->assertSame([['time' => 30, 'layerId' => 'l2', 'area' => true, 'label' => '']], $tracks[1]['waypoints']);
        // Bereich vom Beginn des Ablaufs bis zum ersten Wegpunkt hängt am Verlauf
        $this->assertSame([false, ''], [$tracks[0]['startArea'], $tracks[0]['startLabel']]);
        $this->assertSame([true, 'Pause'], [$tracks[1]['startArea'], $tracks[1]['startLabel']]);
        $this->assertSame($timeline, TextTimeline::sanitize($timeline));

        // Im CSV stehen die Verläufe nummeriert und der Bereich in der letzten Spalte
        $rows = TextTimeline::toRows($timeline);
        $this->assertContains(['1:00', 'Eingang', 'Zuschauer (1)', 'Pause'], $rows);
        $this->assertContains(['0:30', 'Labor', 'Zuschauer (2)', 'Bereich'], $rows);
        $this->assertContains(['0:00', 'Eingang', 'Benito', ''], $rows);

        // Über die API gespeichert kommt dasselbe zurück; Rollen eines Skripts starten ohne Verlauf
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => $timeline])['data']['page']['Content'];
        $this->assertSame($timeline['characters'], $saved['characters']);
    }

    public function testScriptTimecodesReachThePlayerAndTracksAreNumberedFromTheTop(): void
    {
        $script = $this->createPage('Stück', 0, 'script');
        $role = ScriptRole::create(['Title' => 'Benito', 'PageID' => $script['ID']]);
        $role->write();
        $mark = fn (mixed $time, mixed $run = null) => ['type' => 'timecode', 'attrs' => array_filter(['time' => $time, 'run' => $run], fn ($v) => $v !== null)];
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $script['ID'], ['Content' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Vor jeder Marke']]],
            ['type' => 'paragraph', 'attrs' => ['roleIds' => [$role->ID]], 'content' => [
                $mark(30),
                ['type' => 'text', 'text' => 'Willkommen! '],
                $mark(45.4, 2),
                ['type' => 'text', 'text' => 'Nur im zweiten Durchlauf.'],
                $mark('quatsch'),                       // ohne gültige Zeit: fällt weg
            ]],
            ['type' => 'paragraph', 'attrs' => ['isDirection' => true], 'content' => [['type' => 'text', 'text' => 'Licht aus']]],
        ]]])['data']['page']['Content'];
        $marks = array_values(array_filter($saved['content'][1]['content'], fn ($node) => $node['type'] === 'timecode'));
        $this->assertSame([['time' => 30], ['time' => 45, 'run' => 2]], array_column($marks, 'attrs'));
        // Die Marken zählen nicht zum Text (Suche)
        $this->assertStringContainsString('Willkommen! Nur im zweiten Durchlauf.', \App\Text\TextContent::plainText($saved));

        $tokens = \App\Text\TextContent::timecodeTokens($saved);
        $this->assertSame(['text', 'mark', 'text', 'mark', 'text', 'text'], array_column($tokens, 't'));
        $this->assertSame(['t' => 'mark', 'time' => 45, 'run' => 2, 'block' => 1, 'roles' => [$role->ID]], $tokens[3]);
        $this->assertSame([$role->ID], $tokens[2]['roles']);
        $this->assertSame('Willkommen!', $tokens[2]['text']);
        $this->assertTrue($tokens[5]['direction']);
        // Ohne Marken braucht der Player nichts
        $this->assertSame([], \App\Text\TextContent::timecodeTokens(['type' => 'doc', 'content' => [$saved['content'][0]]]));

        // Der Zeitablauf bekommt sie mit; seine Verläufe sind nach dem Start von oben nach unten nummeriert
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $timeline = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $script['ID'], 'Content' => [
            'type'     => 'timeline',
            'duration' => 300,
            'layers'   => [['id' => 'l1', 'title' => 'Eingang'], ['id' => 'l2', 'title' => 'Labor']],
            'characters' => [['id' => 'c1', 'title' => 'Benito', 'tracks' => [
                ['id' => 'unten', 'waypoints' => [['time' => 0, 'layerId' => 'l2']]],
                ['id' => 'spaeter', 'waypoints' => [['time' => 50, 'layerId' => 'l1'], ['time' => 90, 'layerId' => 'l2']]],
                ['id' => 'oben', 'waypoints' => [['time' => 10, 'layerId' => 'l1']]],
            ]]],
        ]])['data']['page'];
        $this->assertSame(['oben', 'spaeter', 'unten'], array_column($timeline['Content']['characters'][0]['tracks'], 'id'));
        $this->assertSame($tokens, $timeline['TypeData']['ScriptCues']);

        // Das Skript kennt Dauer und Durchläufe seines Zeitablaufs (zum Takten)
        $scriptPage = $this->apiOk($this->editor, 'GET', 'page/' . $script['ID'])['page'];
        $this->assertSame(300, $scriptPage['TypeData']['Timelines'][0]['Duration']);
        $this->assertSame(3, $scriptPage['TypeData']['Timelines'][0]['Runs']);
        $this->assertSame([], $scriptPage['TypeData']['Timelines'][0]['Music']);
    }

    public function testWaypointsFollowDeletedLayers(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type'       => 'timeline',
            'duration'   => 300,
            'layers'     => [['id' => 'l1', 'title' => 'Eingang'], ['id' => 'l2', 'title' => 'Labor']],
            'characters' => [['id' => 'c1', 'title' => 'Benito', 'waypoints' => [
                ['time' => 0, 'layerId' => 'l1'],
                ['time' => 60, 'layerId' => 'l2'],
            ]]],
        ]])['data']['page']['Content'];
        $this->assertCount(2, $saved['characters'][0]['tracks'][0]['waypoints']);

        // Ebene weg: der Wegpunkt dorthin verschwindet mit
        $without = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            ...$saved,
            'layers' => [['id' => 'l1', 'title' => 'Eingang']],
        ]])['data']['page']['Content'];
        $this->assertSame([[0, 'l1']], array_map(fn ($w) => [$w['time'], $w['layerId']], $without['characters'][0]['tracks'][0]['waypoints']));
    }

    public function testDurationAndClockAreClamped(): void
    {
        $short = TextTimeline::sanitize(['type' => 'timeline', 'duration' => 1]);
        $long = TextTimeline::sanitize(['type' => 'timeline', 'duration' => 999999]);
        $this->assertSame(TextTimeline::MIN_DURATION, $short['duration']);
        $this->assertSame(TextTimeline::MAX_DURATION, $long['duration']);
        $this->assertNull(TextTimeline::sanitize(['type' => 'timeline', 'startTime' => '25:99'])['startTime']);
        $this->assertSame('09:05', TextTimeline::sanitize(['type' => 'timeline', 'startTime' => ' 09:05 '])['startTime']);
    }

    public function testFormatTime(): void
    {
        $this->assertSame('0:00', TextTimeline::formatTime(0));
        $this->assertSame('2:30', TextTimeline::formatTime(150));
        $this->assertSame('1:02:30', TextTimeline::formatTime(3750));
    }

    public function testRowsForExport(): void
    {
        $timeline = TextTimeline::sanitize([
            'type'   => 'timeline',
            'layers' => [['id' => 'l1', 'title' => 'Eingang', 'color' => 'blue']],
            'points' => [['id' => 'p1', 'layerId' => 'l1', 'time' => 65, 'title' => 'Donner', 'note' => 'laut']],
        ]);
        $this->assertSame(
            [['Zeit', 'Ebene', 'Titel', 'Notiz'], ['1:05', 'Eingang', 'Donner', 'laut']],
            TextTimeline::toRows($timeline)
        );
    }

    // ── Rollen eines Skripts ────────────────────────────────────────────

    /** Skript-Seite mit Rollen; liefert [SeitenID, [Titel => RollenID]] */
    private function createScriptWithRoles(array $titles): array
    {
        $script = $this->createPage('Das Stück', 0, 'script');
        $roles = [];
        foreach ($titles as $index => $title) {
            $role = ScriptRole::create(['Title' => $title, 'PageID' => $script['ID'], 'SortOrder' => $index]);
            $role->write();
            $roles[$title] = (int) $role->ID;
        }
        return [(int) $script['ID'], $roles];
    }

    private function timelineOf(int $pageID): array
    {
        return $this->apiOk($this->editor, 'GET', 'page/' . $pageID)['page']['Content'];
    }

    public function testScriptRolesBecomeCharacters(): void
    {
        [$scriptID, $roles] = $this->createScriptWithRoles(['Benito', 'Hexe']);
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => [
            'type'       => 'timeline',
            'duration'   => 300,
            'layers'     => [['id' => 'l1', 'title' => 'Eingang'], ['id' => 'l2', 'title' => 'Labor']],
            'characters' => [['id' => 'c1', 'title' => 'benito', 'waypoints' => [
                ['time' => 0, 'layerId' => 'l1'],
                ['time' => 60, 'layerId' => 'l2'],
            ]]],
        ]]);

        $linked = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID])['data']['page'];
        $characters = $linked['Content']['characters'];

        // Der gleichnamige Charakter übernimmt die Rolle (samt Weg), die andere kommt dazu
        $this->assertCount(2, $characters);
        $this->assertSame('c1', $characters[0]['id']);
        $this->assertSame($roles['Benito'], $characters[0]['roleId']);
        $this->assertSame('Benito', $characters[0]['title']);
        $this->assertCount(2, $characters[0]['tracks'][0]['waypoints']);
        $this->assertSame($roles['Hexe'], $characters[1]['roleId']);
        $this->assertSame('Hexe', $characters[1]['title']);
        $this->assertSame([], $characters[1]['tracks']);
        $this->assertSame($scriptID, $linked['TypeData']['Script']['ID']);
    }

    public function testRolesViewDataComesWithTheTimeline(): void
    {
        [$scriptID, $roles] = $this->createScriptWithRoles(['Benito', 'Hexe']);
        $page = $this->createPage('Showablauf', 0, 'timeline');

        // Ohne Skript stehen in der Ansicht "Rollen" die eigenen Charaktere —
        // Rollen eines Skripts gibt es dann keine
        $this->assertSame([], $page['TypeData']['Roles']);
        $this->assertNull($page['TypeData']['Script']);

        $linked = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID])['data']['page'];

        // Mit Skript dieselben Daten wie auf der Skript-Seite (ScriptRolesView)
        $this->assertTrue($linked['TypeData']['CanManageRoles']);
        $this->assertSame(array_values($roles), array_column($linked['TypeData']['Roles'], 'ID'));
        $this->assertSame(['Benito', 'Hexe'], array_column($linked['TypeData']['Roles'], 'Title'));
        $this->assertArrayHasKey('EventCasting', $linked['TypeData']['Roles'][0]);

        // Das Skript kennt umgekehrt seinen Zeitablauf (Hinweis oben auf der Skript-Seite)
        $script = $this->apiOk($this->reader, 'GET', 'page/' . $scriptID)['page'];
        $this->assertSame([['ID' => $page['ID'], 'Hash' => $page['Hash'], 'Title' => 'Showablauf', 'Duration' => 300, 'Runs' => 0, 'Music' => []]], $script['TypeData']['Timelines']);
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => 0]);
        $this->assertSame([], $this->apiOk($this->reader, 'GET', 'page/' . $scriptID)['page']['TypeData']['Timelines']);
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID]);

        // Wer nur lesen darf, bekommt den Modus nicht
        $forReader = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page'];
        $this->assertFalse($forReader['TypeData']['CanManageRoles']);
    }

    public function testRoleChangesReachTheTimeline(): void
    {
        [$scriptID, $roles] = $this->createScriptWithRoles(['Benito', 'Hexe']);
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID]);

        // Umbenennen
        $hexe = ScriptRole::get()->byID($roles['Hexe']);
        $hexe->Title = 'Die Hexe';
        $hexe->write();
        $this->assertSame(['Benito', 'Die Hexe'], array_column($this->timelineOf((int) $page['ID'])['characters'], 'title'));

        // Neue Rolle
        ScriptRole::create(['Title' => 'Wirt', 'PageID' => $scriptID, 'SortOrder' => 2])->write();
        $this->assertSame(['Benito', 'Die Hexe', 'Wirt'], array_column($this->timelineOf((int) $page['ID'])['characters'], 'title'));

        // Gelöschte Rolle: der Charakter bleibt, gehört aber zu keiner Rolle mehr
        ScriptRole::get()->byID($roles['Benito'])->delete();
        $characters = $this->timelineOf((int) $page['ID'])['characters'];
        $this->assertSame(['Benito', 'Die Hexe', 'Wirt'], array_column($characters, 'title'));
        $this->assertSame(0, $characters[0]['roleId']);
    }

    public function testUnlinkingKeepsCharacters(): void
    {
        [$scriptID] = $this->createScriptWithRoles(['Benito']);
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID]);

        $loose = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => 0])['data']['page'];
        $this->assertNull($loose['TypeData']['Script']);
        $this->assertSame(['Benito'], array_column($loose['Content']['characters'], 'title'));
        $this->assertSame([0], array_column($loose['Content']['characters'], 'roleId'));
    }

    public function testOnlyScriptsFromTheSameNotebookCanBeLinked(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $document = $this->createPage('Nur ein Text', 0, 'document');
        $elsewhere = $this->createPage('Anderes Notizbuch', 0, 'notebook');
        $other = $this->createPage('Fremdes Stück', (int) $elsewhere['ID'], 'script');

        $wrongType = $this->api($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $document['ID']]);
        $this->assertSame(400, $wrongType['_status']);

        $unknown = $this->api($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => 999999]);
        $this->assertSame(400, $unknown['_status']);

        // Skript aus einem anderen Notizbuch: weder auswählbar noch zuordenbar
        $wrongNotebook = $this->api($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $other['ID']]);
        $this->assertSame(400, $wrongNotebook['_status']);

        $mine = $this->createPage('Unser Stück', 0, 'script');
        $offered = $this->apiOk($this->editor, 'GET', 'page/' . $page['ID'])['page']['TypeData']['Scripts'];
        $this->assertSame([(int) $mine['ID']], array_column($offered, 'ID'));
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $mine['ID']]);
    }

    public function testCharactersWithoutRoleStay(): void
    {
        [$scriptID] = $this->createScriptWithRoles(['Benito']);
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['ScriptPageID' => $scriptID]);

        $content = $this->timelineOf((int) $page['ID']);
        $content['characters'][] = ['id' => 'cx', 'title' => 'Technik', 'color' => 'gray', 'waypoints' => []];
        $saved = $this->apiOk($this->editor, 'PUT', 'update/' . $page['ID'], ['Content' => $content])['data']['page']['Content'];

        $this->assertSame(['Benito', 'Technik'], array_column($saved['characters'], 'title'));
        $this->assertSame(0, $saved['characters'][1]['roleId']);

        // Eine gelöschte Rolle kommt nicht als Charakter zurück, eine vorhandene schon
        $gone = TextTimeline::withRoles($saved, []);
        $this->assertSame([0, 0], array_column($gone['characters'], 'roleId'));
        $this->assertSame($gone, TextTimeline::withRoles($gone, []));
    }

    public function testNotConvertible(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');
        $this->assertSame(400, $this->api($this->editor, 'POST', 'convert/' . $page['ID'], ['Type' => 'document'])['_status']);
    }

    public function testPermissions(): void
    {
        $page = $this->createPage('Showablauf', 0, 'timeline');

        // Mitglieder dürfen sehen, aber nicht bearbeiten
        $seen = $this->apiOk($this->reader, 'GET', 'page/' . $page['ID'])['page'];
        $this->assertFalse($seen['CanEdit']);
        $this->assertSame(403, $this->api($this->reader, 'PUT', 'update/' . $page['ID'], ['Title' => 'Neu'])['_status']);
        $this->assertSame(403, $this->api($this->reader, 'POST', 'store', [
            'OrganizationID' => $this->org->ID,
            'ParentID'       => $this->defaultNotebookID(),
            'Title'          => 'Zweiter Ablauf',
            'Type'           => 'timeline',
        ])['_status']);

        // Ohne das Ansehen-Recht ist die Seite unsichtbar
        $this->memberRole->setPermissionCodes([]);
        $this->memberRole->write();
        $this->assertSame(404, $this->api($this->reader, 'GET', 'page/' . $page['ID'])['_status']);
    }
}
