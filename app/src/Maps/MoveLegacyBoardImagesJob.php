<?php

namespace App\Maps;

use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Zieht Bilder aus alten Lageplänen, die nach der Umwandlung in Boards noch auf dem
 * ToTeam-Server liegen, in den Bunny-Speicher ihrer Organisation um
 * ({@see BoardImage::moveLegacyFiles()}). Eingeplant nach der Migration und wenn eine
 * Organisation ihren Speicher einrichtet; Organisationen ohne Speicher bleiben übrig.
 */
class MoveLegacyBoardImagesJob extends AbstractQueuedJob
{
    public function getTitle()
    {
        return 'Bilder alter Lagepläne in den Bunny-Speicher umziehen';
    }

    /** Immer nur einer in der Queue */
    public function getSignature()
    {
        return md5(static::class);
    }

    public function setup()
    {
        parent::setup();
        $this->totalSteps = 1;
    }

    public function process()
    {
        $moved = BoardImage::moveLegacyFiles();
        $this->addMessage(sprintf('%d Bilder umgezogen', $moved));
        $this->currentStep = 1;
        $this->isComplete = true;
    }

    /** Einplanen, wenn es noch Altdateien gibt */
    public static function queue(): void
    {
        if (BoardImage::get()->filter('LegacyFileID:GreaterThan', 0)->exists()) {
            QueuedJobService::singleton()->queueJob(new self());
        }
    }
}
