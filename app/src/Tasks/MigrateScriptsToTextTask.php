<?php

namespace App\Tasks;

use App\Text\ScriptMigration;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Überführt alte Skripte in Text-Seiten (siehe {@see ScriptMigration}).
 * Läuft auch automatisch bei dev/build; idempotent.
 */
class MigrateScriptsToTextTask extends BuildTask
{
    protected string $title = 'Skripte ins Text-Totem überführen';
    protected static string $description = 'Wandelt Script/ScriptParagraph in Text-Seiten vom Typ Skript um (Rollen, Events, Besetzungen bleiben erhalten).';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $stats = ScriptMigration::run(fn (string $message) => $output->writeln($message));
        $output->writeln(sprintf(
            'Fertig: %d Skripte, %d Rollen, %d Rechte-Rollen angepasst.',
            $stats['scripts'],
            $stats['roles'],
            $stats['permissions']
        ));
        return Command::SUCCESS;
    }
}
