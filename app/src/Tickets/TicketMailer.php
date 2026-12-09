<?php

namespace App\Tickets;

use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Environment;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * E-Mails zu Ticketbuchungen: Bestätigung mit Ticket-Link und Stornierung.
 * Wie LoginCodeMailer nach bestem Bemühen — scheitert der Versand, bleibt die
 * Buchung trotzdem bestehen (die Verwaltung kann die Mail erneut senden).
 */
class TicketMailer
{
    public static function sendConfirmation(TicketBooking $booking): bool
    {
        if (!$booking->Email) {
            return false;
        }
        $show = $booking->Show();
        $event = $show->Event();
        $seats = $booking->groupedSeatLabels();
        $url = $booking->ticketURL();
        $place = self::placeLine($event);

        $text = "Hallo {$booking->Name},\n\n"
            . "vielen Dank für deine Buchung! Hier sind deine Tickets:\n\n"
            . "{$event->Title}\n"
            . $show->displayTitle() . "\n"
            . ($place ? $place . "\n" : '')
            . "\nBuchungsnummer: {$booking->Code}\n"
            . ((int) $booking->SeatCount === 1 ? "Platz: " : "Plätze:\n") . ((int) $booking->SeatCount === 1 ? $seats[0] : '- ' . implode("\n- ", $seats)) . "\n"
            . ($show->Info ? "\nHinweis: {$show->Info}\n" : '')
            . "\nDein Ticket (zum Vorzeigen am Einlass) und die Möglichkeit zu stornieren:\n{$url}\n\n"
            . "Bitte bring die Buchungsnummer oder den Link zur Vorstellung mit.\n\n"
            . self::signature($event);

        $html = '<p>Hallo ' . self::e($booking->Name) . ',</p>'
            . '<p>vielen Dank für deine Buchung! Hier sind deine Tickets:</p>'
            . '<table cellpadding="0" cellspacing="0" style="border:1px solid #ddd;border-radius:8px;padding:16px;font-family:sans-serif;">'
            . '<tr><td style="padding:16px;">'
            . '<p style="margin:0 0 4px;font-size:20px;font-weight:bold;">' . self::e($event->Title) . '</p>'
            . '<p style="margin:0 0 4px;">' . self::e($show->displayTitle()) . '</p>'
            . ($place ? '<p style="margin:0 0 12px;color:#555;">' . self::e($place) . '</p>' : '')
            . '<p style="margin:0 0 4px;color:#555;">Buchungsnummer</p>'
            . '<p style="margin:0 0 12px;font-size:24px;font-weight:bold;letter-spacing:2px;">' . self::e($booking->Code) . '</p>'
            . '<p style="margin:0 0 4px;color:#555;">' . ((int) $booking->SeatCount === 1 ? 'Platz' : 'Plätze') . '</p>'
            . '<p style="margin:0;">' . implode('<br>', array_map([self::class, 'e'], $seats)) . '</p>'
            . ($show->Info ? '<p style="margin:12px 0 0;"><strong>Hinweis:</strong> ' . self::e($show->Info) . '</p>' : '')
            . '</td></tr></table>'
            . '<p><a href="' . self::e($url) . '" style="display:inline-block;padding:10px 18px;background:#1d4ed8;color:#fff;border-radius:6px;text-decoration:none;">Ticket anzeigen</a></p>'
            . '<p>Dort findest du auch einen QR-Code für den Einlass und kannst die Buchung stornieren, falls du doch nicht kommen kannst.</p>'
            . '<p>' . nl2br(self::e(self::signature($event))) . '</p>';

        $sent = self::send($booking->Email, 'Deine Tickets: ' . $event->Title, $text, $html);
        if ($sent) {
            $booking->EmailSentAt = DBDatetime::now()->Rfc2822();
            $booking->write();
        }
        return $sent;
    }

    public static function sendCancellation(TicketBooking $booking): bool
    {
        if (!$booking->Email) {
            return false;
        }
        $show = $booking->Show();
        $event = $show->Event();
        $seats = $booking->groupedSeatLabels();

        $text = "Hallo {$booking->Name},\n\n"
            . "deine Buchung {$booking->Code} für „{$event->Title}“ ({$show->displayTitle()}) wurde storniert.\n"
            . "Freigegeben: " . implode(', ', $seats) . "\n\n"
            . self::signature($event);
        $html = '<p>Hallo ' . self::e($booking->Name) . ',</p>'
            . '<p>deine Buchung <strong>' . self::e($booking->Code) . '</strong> für „' . self::e($event->Title) . '“ ('
            . self::e($show->displayTitle()) . ') wurde storniert.</p>'
            . '<p>Freigegeben: ' . self::e(implode(', ', $seats)) . '</p>'
            . '<p>' . nl2br(self::e(self::signature($event))) . '</p>';

        return self::send($booking->Email, 'Buchung storniert: ' . $event->Title, $text, $html);
    }

    private static function placeLine($event): string
    {
        $address = trim(implode(', ', array_filter([
            $event->Location,
            $event->Street,
            trim($event->PostalCode . ' ' . $event->City),
        ])));
        return $address;
    }

    private static function signature($event): string
    {
        $org = $event->Organization();
        return 'Viele Grüße' . "\n" . ($org && $org->exists() ? $org->Title : 'Dein ToTeam-Team');
    }

    private static function e(?string $value): string
    {
        return Convert::raw2xml((string) $value);
    }

    private static function send(string $to, string $subject, string $text, string $html): bool
    {
        try {
            $email = Email::create()
                ->setTo($to)
                ->setSubject($subject)
                ->html('<div style="font-family:sans-serif;font-size:15px;line-height:1.5;color:#222;">' . $html . '</div>')
                ->text($text);

            $from = Environment::getEnv('MAIL_FROM_ADDRESS');
            if ($from) {
                $email->setFrom($from);
            }

            $email->send();
            return true;
        } catch (\Throwable $e) {
            error_log('TicketMailer::send fehlgeschlagen: ' . $e->getMessage());
            return false;
        }
    }
}
