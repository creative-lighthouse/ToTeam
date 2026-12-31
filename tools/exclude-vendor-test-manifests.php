<?php

/**
 * Hält Vendor-Testklassen aus dem SilverStripe-Klassenmanifest heraus.
 *
 * silverleague/ideannotator bringt Testklassen mit, die von `Page` und
 * `PageController` erben. Diese Anwendung ist headless und hat weder
 * silverstripe/cms noch eigene Page-Klassen (seit „Reworked Landing Page").
 * Im Testlauf baut SapphireTest das Manifest inklusive Tests auf und lädt dabei
 * jede Klasse – TestAnnotatorPage schlägt dann mit „Class 'Page' not found"
 * fehl, und zwar noch vor dem ersten Test, also für die gesamte Suite.
 *
 * Eine leere Datei `_manifest_exclude` im Verzeichnis lässt SilverStripe es
 * überspringen (ManifestFileFinder::EXCLUDE_FILE). Composer löscht die Datei
 * bei jedem install/update wieder, deshalb legt dieses Skript sie als
 * post-install-/post-update-Schritt erneut an.
 */

$directories = [
    __DIR__ . '/../vendor/silverleague/ideannotator/tests',
];

foreach ($directories as $directory) {
    if (!is_dir($directory)) {
        continue;
    }

    $marker = $directory . '/_manifest_exclude';

    if (!file_exists($marker)) {
        file_put_contents($marker, '');
    }
}
