<?php

namespace App\Tests\Text;

use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextComment;
use App\Text\TextCommentLike;
use App\Text\TextPage;
use App\Text\TextPageActivity;

/**
 * Sperren von Seiten (sofort/geplant, wer entsperren darf) und Kommentare
 * (Threads, Antworten, Likes, Bearbeiten/Löschen).
 */
class TextLockCommentTest extends TextApiTestCase
{
    public function testLockBlocksEditingForEveryone(): void
    {
        $page = $this->createPage('Drehbuch', 0, 'document', null, self::doc('Szene 1'));
        $locked = $this->apiOk($this->editor, 'POST', 'lock/' . $page['ID'])['data']['page'];
        $this->assertTrue($locked['Lock']['Active']);
        $this->assertFalse($locked['CanEdit']);
        $this->assertTrue($locked['CanEditUnlocked']);
        $this->assertTrue($locked['Lock']['CanManage']);

        foreach ([$this->editor, $this->admin] as $who) {
            $res = $this->api($who, 'PUT', 'update/' . $page['ID'], ['BaseVersion' => $page['Version'], 'Title' => 'Neu']);
            $this->assertSame(423, $res['_status']);
        }
        $this->assertSame(423, $this->api($this->editor, 'DELETE', 'remove/' . $page['ID'])['_status']);
        // Leser: weiterhin schlicht 403
        $this->assertSame(403, $this->api($this->reader, 'PUT', 'update/' . $page['ID'], ['Title' => 'X'])['_status']);

        // Unterseiten anlegen geht weiter
        $this->createPage('Anhang', $page['ID']);

        $this->assertTrue(TextPage::get()->byID($page['ID'])->isLocked());
        $this->assertSame('Drehbuch', TextPage::get()->byID($page['ID'])->Title);
    }

    public function testOnlyCreatorAndPermittedCanUnlock(): void
    {
        $page = $this->createPage('Skript', 0, 'document', $this->editor);

        // Ein zweiter Redakteur sperrt die Seite des ersten
        $other = $this->createOrgMember('Rita', 'Redaktion', $this->org, $this->editorRole);
        $this->apiOk($other, 'POST', 'lock/' . $page['ID']);
        // ... kann die Sperre dann aber selbst nicht mehr ändern
        $this->assertSame(403, $this->api($other, 'POST', 'unlock/' . $page['ID'])['_status']);
        $this->assertSame(403, $this->api($other, 'POST', 'lock/' . $page['ID'], ['end' => date('c', time() + 3600)])['_status']);
        $this->assertSame(403, $this->api($this->reader, 'POST', 'unlock/' . $page['ID'])['_status']);

        // Ersteller darf
        $this->apiOk($this->editor, 'POST', 'unlock/' . $page['ID']);
        $this->assertFalse(TextPage::get()->byID($page['ID'])->hasLock());

        // Mit NOTES_LOCK darf man es auch ohne Bearbeitungsrecht
        $this->apiOk($other, 'POST', 'lock/' . $page['ID']);
        $lockRole = OrgRole::create(['Title' => 'Regie', 'OrganizationID' => $this->org->ID]);
        $lockRole->setPermissionCodes([OrgPermissions::NOTES_LOCK, OrgPermissions::NOTES_DOCUMENTS_VIEW]);
        $lockRole->write();
        $director = $this->createOrgMember('Dora', 'Regie', $this->org, $lockRole);
        $this->apiOk($director, 'POST', 'unlock/' . $page['ID']);

        // Admin ebenso
        $this->apiOk($other, 'POST', 'lock/' . $page['ID']);
        $this->apiOk($this->admin, 'POST', 'unlock/' . $page['ID']);

        // Leser ohne Rechte können nicht sperren
        $this->assertSame(403, $this->api($this->reader, 'POST', 'lock/' . $page['ID'])['_status']);
    }

    public function testScheduledLock(): void
    {
        $page = $this->createPage('Später');
        $start = time() + 3600;
        $end = $start + 3600;
        $res = $this->apiOk($this->editor, 'POST', 'lock/' . $page['ID'], ['start' => date('c', $start), 'end' => date('c', $end)])['data']['page'];
        $this->assertFalse($res['Lock']['Active']);
        $this->assertTrue($res['CanEdit']);
        $this->assertFalse($res['CanLock']);

        $stored = TextPage::get()->byID($page['ID']);
        $this->assertFalse($stored->isLocked());
        $this->assertTrue($stored->isLocked($start + 10));
        $this->assertFalse($stored->isLocked($end));
        $this->assertFalse($stored->hasLock($end + 1));

        // Ende vor Beginn
        $bad = $this->api($this->editor, 'POST', 'lock/' . $page['ID'], ['start' => date('c', $start), 'end' => date('c', $start - 60)]);
        $this->assertSame(400, $bad['_status']);
    }

    public function testCommentsRepliesAndLikes(): void
    {
        $page = $this->createPage('Text', 0, 'document', null, self::doc('Es war einmal ein Verein.'));

        // Leser darf kommentieren, auch wenn die Seite gesperrt ist
        $this->apiOk($this->editor, 'POST', 'lock/' . $page['ID']);
        $res = $this->apiOk($this->reader, 'POST', 'commentStore/' . $page['ID'], [
            'content' => 'Welcher Verein?',
            'quote'   => 'Verein',
            'prefix'  => str_repeat('x', 100) . 'Es war einmal ein ',
            'suffix'  => '.',
        ])['data'];
        $id = $res['id'];
        $this->assertCount(1, $res['comments']);
        $thread = $res['comments'][0];
        $this->assertSame('Welcher Verein?', $thread['Content']);
        $this->assertSame('Verein', $thread['Quote']);
        $this->assertSame(TextComment::CONTEXT_LENGTH, mb_strlen($thread['Prefix']));
        $this->assertSame('Lea Leserin', $thread['Author']['Name']);
        $this->assertTrue($thread['CanEdit']);

        // Ohne Textstelle kein Kommentar, ohne Inhalt auch nicht
        $this->assertSame(400, $this->api($this->reader, 'POST', 'commentStore/' . $page['ID'], ['content' => 'x'])['_status']);
        $this->assertSame(400, $this->api($this->reader, 'POST', 'commentStore/' . $page['ID'], ['content' => ' ', 'quote' => 'a'])['_status']);

        // Antwort
        $res = $this->apiOk($this->editor, 'POST', 'commentStore/' . $page['ID'], ['content' => 'Unserer!', 'parentId' => $id])['data'];
        $this->assertCount(1, $res['comments']);
        $this->assertCount(1, $res['comments'][0]['Replies']);
        $replyID = $res['comments'][0]['Replies'][0]['ID'];
        // Antwort auf Antwort gibt es nicht
        $this->assertSame(404, $this->api($this->editor, 'POST', 'commentStore/' . $page['ID'], ['content' => 'x', 'parentId' => $replyID])['_status']);

        // Likes umschalten
        $like = $this->apiOk($this->editor, 'POST', 'commentLike/' . $id)['data'];
        $this->assertTrue($like['Liked']);
        $this->assertSame(1, $like['LikeCount']);
        $this->apiOk($this->admin, 'POST', 'commentLike/' . $id);
        $list = $this->apiOk($this->editor, 'GET', 'comments/' . $page['ID'])['comments'];
        $this->assertSame(2, $list[0]['LikeCount']);
        $this->assertTrue($list[0]['Liked']);
        $like = $this->apiOk($this->editor, 'POST', 'commentLike/' . $id)['data'];
        $this->assertFalse($like['Liked']);
        $this->assertSame(1, $like['LikeCount']);

        // Außenstehende sehen nichts
        $this->assertSame(404, $this->api($this->outsider, 'GET', 'comments/' . $page['ID'])['_status']);
        $this->assertSame(404, $this->api($this->outsider, 'POST', 'commentLike/' . $id)['_status']);
    }

    public function testEditAndDeleteRights(): void
    {
        $page = $this->createPage('Text', 0, 'document', null, self::doc('Hallo'));
        $id = $this->apiOk($this->reader, 'POST', 'commentStore/' . $page['ID'], ['content' => 'A', 'quote' => 'Hallo'])['data']['id'];
        $this->apiOk($this->editor, 'POST', 'commentStore/' . $page['ID'], ['content' => 'B', 'parentId' => $id]);
        $this->apiOk($this->admin, 'POST', 'commentLike/' . $id);

        // Nur die Autorin ändert
        $this->assertSame(403, $this->api($this->editor, 'POST', 'commentUpdate/' . $id, ['content' => 'X'])['_status']);
        $updated = $this->apiOk($this->reader, 'POST', 'commentUpdate/' . $id, ['content' => 'A2'])['data']['comments'][0];
        $this->assertSame('A2', $updated['Content']);
        $this->assertNotNull($updated['EditedAt']);

        // Redakteur darf fremde Kommentare nicht löschen, Admin schon — samt Antworten und Likes
        $this->assertSame(403, $this->api($this->editor, 'POST', 'commentRemove/' . $id)['_status']);
        $this->assertSame([], $this->apiOk($this->admin, 'POST', 'commentRemove/' . $id)['data']['comments']);
        $this->assertSame(0, TextComment::get()->filter('PageID', $page['ID'])->count());
        $this->assertSame(0, TextCommentLike::get()->count());
    }

    public function testSheetsCannotBeCommentedAndCommentsDieWithPage(): void
    {
        $sheet = $this->createPage('Tabelle', 0, 'sheet');
        $this->assertFalse($sheet['CanComment']);
        $this->assertSame(400, $this->api($this->editor, 'POST', 'commentStore/' . $sheet['ID'], ['content' => 'x', 'quote' => 'y'])['_status']);

        $page = $this->createPage('Text', 0, 'document', null, self::doc('Hallo'));
        $this->assertTrue($page['CanComment']);
        $id = $this->apiOk($this->reader, 'POST', 'commentStore/' . $page['ID'], ['content' => 'A', 'quote' => 'Hallo'])['data']['id'];
        $this->apiOk($this->editor, 'POST', 'commentStore/' . $page['ID'], ['content' => 'B', 'parentId' => $id]);
        TextPage::get()->byID($page['ID'])->delete();
        $this->assertSame(0, TextComment::get()->count());
    }

    public function testActivitiesAppearInVersions(): void
    {
        $page = $this->createPage('Drehbuch');
        $this->apiOk($this->editor, 'POST', 'lock/' . $page['ID'], ['end' => date('c', time() + 7200)]);
        $this->apiOk($this->editor, 'POST', 'unlock/' . $page['ID']);
        $this->apiOk($this->editor, 'PUT', 'visibility/' . $page['ID'], ['RoleIDs' => [$this->editorRole->ID]]);
        // Unverändert speichern: kein neuer Eintrag
        $this->apiOk($this->editor, 'PUT', 'visibility/' . $page['ID'], ['RoleIDs' => [$this->editorRole->ID]]);

        $activities = $this->apiOk($this->editor, 'GET', 'versions/' . $page['ID'])['activities'];
        $this->assertSame(['visibility', 'unlock', 'lock'], array_column($activities, 'Action'));
        $this->assertSame('Nur: Redaktion', $activities[0]['Detail']);
        $this->assertStringStartsWith('bis ', $activities[2]['Detail']);
        $this->assertSame('Eddi Redakteur', $activities[2]['Member']['Name']);
    }

    public function testAttendanceChangesAreMerged(): void
    {
        $page = TextPage::get()->byID($this->createPage('Protokoll')['ID']);
        TextPageActivity::log($page, $this->editor, 'attendance', 'Lea Leserin: anwesend');
        TextPageActivity::log($page, $this->editor, 'attendance', 'Ada Admin: anwesend');
        TextPageActivity::log($page, $this->editor, 'attendance', 'Lea Leserin: abwesend');
        $this->assertSame(1, $page->Activities()->count());
        $this->assertSame('Ada Admin: anwesend; Lea Leserin: abwesend', $page->Activities()->first()->Detail);

        TextPageActivity::log($page, $this->admin, 'attendance', 'Lea Leserin: anwesend');
        $this->assertSame(2, $page->Activities()->count());
    }
}
