<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents;

use Analog\Analog;
use Galette\Core\GaletteMail;
use Galette\Core\I18n;
use Galette\Core\Logs;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Entity\Texts;
use Galette\Util\Currency;
use GaletteEvents\Repository\Bookings;
use Slim\Routing\RouteParser;

/**
 * Emails sent to members about their bookings
 *
 * Texts are core ones, declared by the plugin: they are edited from the emails content page.
 * To be called once changes are stored. An email that cannot be sent is logged, and never
 * stops anything.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Notifier
{
    /** Booking has been made */
    public const string TEXT_BOOKED = 'events_booked';
    /** Booking has been changed */
    public const string TEXT_CHANGED = 'events_changed';
    /** Booking has been cancelled, or removed by staff */
    public const string TEXT_CANCELLED = 'events_cancelled';
    /** Dates or place of the event have changed */
    public const string TEXT_EVENT_CHANGED = 'events_event_changed';
    /** Event has been removed */
    public const string TEXT_EVENT_REMOVED = 'events_event_removed';
    /** Event begins soon */
    public const string TEXT_REMINDER = 'events_reminder';

    /**
     * Constructor
     *
     * @param Preferences       $preferences Core preferences
     * @param EventsPreferences $eventsprefs Plugin preferences
     * @param ObjectFactory     $factory     Object factory
     * @param I18n              $i18n        I18n instance
     * @param RouteParser       $routeparser Route parser
     * @param Currency          $currency    Currency of the instance
     */
    public function __construct(
        private Preferences $preferences,
        private EventsPreferences $eventsprefs,
        private ObjectFactory $factory,
        private I18n $i18n,
        private RouteParser $routeparser,
        private Currency $currency
    ) {
    }

    /**
     * Get default texts, translated in current language
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
     */
    public static function getTexts(): array
    {
        return [
            [
                'tref'      => self::TEXT_BOOKED,
                'tsubject'  => _T("[{ASSO_NAME}] Your booking for {EVENT_NAME}", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}Your booking for {EVENT_NAME} is confirmed.{NEWLINE}{NEWLINE}{EVENT_PERIOD}{NEWLINE}{EVENT_LOCATION}{NEWLINE}{BOOKING_DETAILS}{NEWLINE}{NEWLINE}{EVENT_URL}{NEWLINE}{NEWLINE}See you soon!{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Event booked", "events")
            ],
            [
                'tref'      => self::TEXT_CHANGED,
                'tsubject'  => _T("[{ASSO_NAME}] Your booking for {EVENT_NAME} has been changed", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}Your booking for {EVENT_NAME} has been changed. It is now:{NEWLINE}{NEWLINE}{EVENT_PERIOD}{NEWLINE}{EVENT_LOCATION}{NEWLINE}{BOOKING_DETAILS}{NEWLINE}{NEWLINE}{EVENT_URL}{NEWLINE}{NEWLINE}See you soon!{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Booking changed", "events")
            ],
            [
                'tref'      => self::TEXT_CANCELLED,
                'tsubject'  => _T("[{ASSO_NAME}] Your booking for {EVENT_NAME} has been cancelled", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}Your booking for {EVENT_NAME} ({EVENT_PERIOD}) has been cancelled.{NEWLINE}{NEWLINE}{EVENT_URL}{NEWLINE}{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Booking cancelled", "events")
            ],
            [
                'tref'      => self::TEXT_EVENT_CHANGED,
                'tsubject'  => _T("[{ASSO_NAME}] {EVENT_NAME}: dates or place have changed", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}Dates or place of {EVENT_NAME}, that you booked, have changed. Please note the new ones:{NEWLINE}{NEWLINE}{EVENT_PERIOD}{NEWLINE}{EVENT_LOCATION}{NEWLINE}{NEWLINE}Your booking is kept; you can change or cancel it from the event page:{NEWLINE}{EVENT_URL}{NEWLINE}{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Event dates or place changed", "events")
            ],
            [
                'tref'      => self::TEXT_EVENT_REMOVED,
                'tsubject'  => _T("[{ASSO_NAME}] {EVENT_NAME} has been cancelled", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}We are sorry: {EVENT_NAME} ({EVENT_PERIOD}), that you booked, has been cancelled.{NEWLINE}{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Event removed", "events")
            ],
            [
                'tref'      => self::TEXT_REMINDER,
                'tsubject'  => _T("[{ASSO_NAME}] {EVENT_NAME} is coming soon", "events"),
                'tbody'     => _T("Hello {NAME_ADH},{NEWLINE}{EVENT_NAME} is coming soon, and you booked it:{NEWLINE}{NEWLINE}{EVENT_PERIOD}{NEWLINE}{EVENT_LOCATION}{NEWLINE}{BOOKING_DETAILS}{NEWLINE}{NEWLINE}{EVENT_URL}{NEWLINE}{NEWLINE}See you soon!{NEWLINE}(this email was sent automatically)", "events"),
                'tcomment'  => _T("Event reminder", "events")
            ]
        ];
    }

    /**
     * Get patterns texts may use, besides core ones
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    public static function getPatterns(): array
    {
        return [
            'event_name'        => [
                'title'     => _T("Event name", "events"),
                'pattern'   => '/{EVENT_NAME}/'
            ],
            'event_period'      => [
                'title'     => _T("Dates and times of the event", "events"),
                'pattern'   => '/{EVENT_PERIOD}/'
            ],
            'event_location'    => [
                'title'     => _T("Place of the event", "events"),
                'pattern'   => '/{EVENT_LOCATION}/'
            ],
            'event_url'         => [
                'title'     => _T("Event page address", "events"),
                'pattern'   => '/{EVENT_URL}/'
            ],
            'booking_details'   => [
                'title'     => _T("Attendees, activities and amount of the booking", "events"),
                'pattern'   => '/{BOOKING_DETAILS}/'
            ]
        ];
    }

    /**
     * Are emails sent to members?
     */
    public function isEnabled(): bool
    {
        return $this->eventsprefs->notifiesMembers()
            && $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED;
    }

    /**
     * Send an email about a booking to its member
     *
     * @param string  $ref     Text reference, one of the TEXT_* constants
     * @param Booking $booking Booking
     *
     * @return bool Whether the email has been sent
     */
    public function notify(string $ref, Booking $booking): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        $about = 'Event email "' . $ref . '" for booking #' . $booking->getId();
        $current_lang = $this->i18n->getID();
        try {
            $event = $booking->getEvent();
            //nothing to tell about past events
            if ($event === null || $event->getEndDate() < date('Y-m-d')) {
                return false;
            }

            $member = $booking->getMember();
            if ($member->id === null || $member->getEmail() === '') {
                Analog::log($about . ' not sent: member #' . $booking->getMemberId() . ' has no email address.', Analog::INFO);
                return false;
            }

            //dates and amounts are written in the language of the member
            $this->i18n->changeLanguage($member->language);

            $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
            $texts->setMember($member)->setNoContribution();
            $texts->getTexts($ref, $member->language);
            //replacements are HTML
            $texts->setReplacements([
                'event_name'        => htmlspecialchars($event->getName()),
                'event_period'      => htmlspecialchars($event->getPeriod()),
                'event_location'    => htmlspecialchars($event->getLocation()),
                'event_url'         => htmlspecialchars(
                    rtrim($this->preferences->getURL(), '/')
                    . $this->routeparser->urlFor('events_event_show', ['id' => (string)$event->getId()])
                ),
                'booking_details'   => $this->getDetails($booking)
            ]);

            $mail = $this->factory->make(GaletteMail::class);
            $mail->setSubject($texts->getSubject());
            $mail->setRecipients([$member->getEmail() => $member->sname]);
            $mail->setMessage($texts->getBody());
            $sent = $mail->send() === GaletteMail::MAIL_SENT;
            if (!$sent) {
                Analog::log($about . ' has not been sent: ' . implode(', ', $mail->getErrors()), Analog::WARNING);
            }
            return $sent;
        } catch (\Throwable $e) {
            Logs::exception($e, $about . ' has not been sent.', Analog::WARNING);
            return false;
        } finally {
            $this->i18n->changeLanguage($current_lang);
        }
    }

    /**
     * Send an email to the members of several bookings
     *
     * @param string        $ref      Text reference, one of the TEXT_* constants
     * @param list<Booking> $bookings Bookings
     *
     * @return int Number of emails sent
     */
    public function notifyAll(string $ref, array $bookings): int
    {
        return count(array_filter($bookings, fn(Booking $booking): bool => $this->notify($ref, $booking)));
    }

    /**
     * Remind members of the events they booked; each booking is reminded once
     *
     * @return int Number of emails sent
     */
    public function sendReminders(): int
    {
        $sent = 0;
        $repository = $this->factory->make(Bookings::class);
        foreach ($repository->getToRemind($this->eventsprefs->getReminderDays()) as $booking) {
            if ($this->notify(self::TEXT_REMINDER, $booking)) {
                $booking->storeReminder();
                ++$sent;
            }
        }
        return $sent;
    }

    /**
     * Describe a booking as HTML, one information per line
     *
     * @param Booking $booking Booking
     */
    private function getDetails(Booking $booking): string
    {
        $details = [_T("Attendees:", "events") . ' ' . $booking->getNumberPeople()];
        $activities = $booking->getCheckedActivities();
        if ($activities !== []) {
            $details[] = _T("Activities:", "events") . ' ' . implode(', ', $activities);
        }
        if ($booking->getAmount() > 0) {
            $details[] = _T("Amount:", "events") . ' ' . $this->currency->format($booking->getAmount())
                . ($booking->isPaid() ? ' (' . _T("Paid", "events") . ')' : '');
        }
        return implode('<br/>', array_map(htmlspecialchars(...), $details));
    }
}
