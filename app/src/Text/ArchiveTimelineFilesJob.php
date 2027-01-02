<?php

namespace App\Text;

use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Verschiebt Musik und Bilder eines Zeitablaufs, die dort nicht mehr vorkommen,
 * ins Archiv des Bunny-Speichers — und wieder benutzte zurück
 * ({@see TextFileArchive}). Eingeplant nach dem Speichern der Seite, mit der
 * Schonfrist als Vorlauf.
 */
class ArchiveTimelineFilesJob extends AbstractQueuedJob
{
    public function __construct(int $pageID = 0)
    {
        if ($pageID) {
            $this->pageID = $pageID;
        }
    }

    public function getTitle()
    {
        return 'Unbenutzte Dateien eines Zeitablaufs archivieren (Seite ' . (int) $this->pageID . ')';
    }

    /** Je Seite nur einer in der Queue */
    public function getSignature()
    {
        return md5(static::class . ':' . (int) $this->pageID);
    }

    public function setup()
    {
        parent::setup();
        $this->totalSteps = 1;
    }

    public function process()
    {
        $page = TextPage::get()->byID((int) $this->pageID);
        if ($page) {
            $result = TextFileArchive::run($page);
            $this->addMessage(sprintf(
                '%d archiviert, %d zurückgeholt, %d fehlgeschlagen',
                $result['archived'],
                $result['restored'],
                $result['failed']
            ));
            $this->again = $result['waiting'];
        }
        $this->currentStep = 1;
        $this->isComplete = true;
    }

    /** Waren Dateien noch in der Schonfrist, später noch einmal nachsehen */
    public function afterComplete()
    {
        if ($this->again) {
            self::queueFor((int) $this->pageID);
        }
    }

    public static function queueFor(int $pageID): void
    {
        QueuedJobService::singleton()->queueJob(
            new self($pageID),
            date('Y-m-d H:i:s', time() + TextFileArchive::GRACE_SECONDS + 30)
        );
    }
}
