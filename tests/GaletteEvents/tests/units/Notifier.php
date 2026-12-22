<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\tests\units;

use Analog\Analog;
use Galette\Core\GaletteMail;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Galette\Tests\Fixtures\RecordingPHPMailer;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\Console\Reminders;
use GaletteEvents\EventsPreferences;
use GaletteEvents\Notifier as EventsNotifier;
use GaletteEvents\tests\EventsFixtures;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_replace;
use function Safe\strtotime;

/**
 * Emails to members tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Notifier extends GaletteRoutingTestCase
{
    use EventsFixtures;

    protected int $seed = 20261220093012;
    protected bool $load_plugins = true;

    private RecordingPHPMailer $mailer;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->setRawPreference(EventsPreferences::NOTIFY_MEMBERS, value: true);
        $this->setRawPreference(EventsPreferences::REMINDER_DAYS, 2);
        $this->mailer = new RecordingPHPMailer();
        GaletteMail::setMailerFactory(function (): RecordingPHPMailer {
            //each email has its own mailer outside of tests: forget former recipients
            $this->mailer->clearAllRecipients();
            return $this->mailer;
        });
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        GaletteMail::setMailerFactory(factory: null);
        $this->login->logout();
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Post a form
     *
     * @param string                $route Route name
     * @param array<string, string> $args  Route arguments
     * @param array<string, mixed>  $data  Posted data
     */
    private function post(string $route, array $args, array $data): ResponseInterface
    {
        $test_response = $this->app->handle($this->createRequest($route, $args, 'POST')->withParsedBody($data));
        $this->flash_data = [];
        return $test_response;
    }

    /**
     * Post a booking
     *
     * @param ?int                 $id   Booking ID, null for a new one
     * @param array<string, mixed> $data Posted data
     */
    private function book(?int $id, array $data): void
    {
        $this->post(
            route: $id === null ? 'events_storebooking_add' : 'events_storebooking_edit',
            args: $id === null ? [] : ['id' => (string)$id],
            data: $data + ['id' => (string)$id, 'number_people' => '1', 'booking_date' => date('Y-m-d'), 'save' => '1']
        );
    }

    /**
     * Check emails sent since last call
     *
     * @param array<int, array{Adherent, string}> $expected Recipient and start of the subject of each email
     *
     * @return list<string> Bodies
     */
    private function expectEmails(array $expected): array
    {
        $this->assertSame(
            array_map(fn(array $email): array => [[$email[0]->getEmail()], $email[1]], $expected),
            array_map(
                fn(array $email): array => [$email['recipients'], preg_replace('/^\[.*?\] /', '', $email['subject'])],
                $this->mailer->sent
            )
        );
        $bodies = array_column($this->mailer->sent, 'body');
        $this->mailer->sent = [];
        return $bodies;
    }

    /**
     * Texts are listed with core ones, with their patterns
     */
    public function testTexts(): void
    {
        $texts = $this->container->make(Texts::class, ['preferences' => $this->preferences]);
        $refs = array_column($texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG), 'tref');
        foreach (EventsNotifier::getTexts() as $text) {
            $this->assertContains($text['tref'], $refs);
            $this->assertLessThanOrEqual(20, strlen($text['tref']));
        }
        $texts->setCurrent(EventsNotifier::TEXT_REMINDER);
        $this->assertArrayHasKey('booking_details', $texts->getLegend()['plugin']['patterns']);
    }

    /**
     * Members are told about their bookings, once they are stored
     */
    public function testBookings(): void
    {
        $member = $this->getMemberOne();
        $meal = $this->insertActivity('Meal & drinks');
        $event = $this->insertEvent('Night & day', ['price' => 10, 'capacity' => 3]);
        $this->linkActivity($event, $meal);
        $data = ['event' => (string)$event];

        $this->logMember($this->dataAdherentOne());
        $this->book(id: null, data: $data + ['number_people' => '4']);
        $this->expectLogEntry(Analog::ERROR, 'There are only 3 places left');
        $this->expectEmails([]);

        $this->book(id: null, data: $data + ['number_people' => '2', 'activities' => [(string)$meal]]);
        [$body] = $this->expectEmails([[$member, 'Your booking for Night & day']]);
        $this->assertStringContainsString("Attendees: 2\nActivities: Meal & drinks\nAmount: €20.00\n", $body);
        $this->assertStringContainsString($this->routeparser->urlFor('events_event_show', ['id' => (string)$event]), $body);
        $this->assertStringNotContainsString('{', $body);

        $id = (int)$this->container->make(\GaletteEvents\Repository\Bookings::class)->getMemberBookings($member->id)[0]->getId();
        $this->book($id, $data + ['number_people' => '2', 'activities' => [(string)$meal], 'comment' => 'Late']);
        $this->assertSame('Late', $this->getBookingRow($id)['comment']);
        $this->expectEmails([]);
        $this->book($id, $data + ['number_people' => '3']);
        $this->expectEmails([[$member, 'Your booking for Night & day has been changed']]);

        $this->post('events_do_cancel_booking', ['id' => (string)$id], ['confirm' => '1']);
        $this->assertSame(0, $this->countBookings($event));
        $this->expectEmails([[$member, 'Your booking for Night & day has been cancelled']]);
    }

    /**
     * Names are plain text, even when they look like HTML
     */
    public function testNames(): void
    {
        $member = $this->getMemberOne();
        $activity = $this->insertActivity('Meal <vegan>');
        $event = $this->insertEvent('Workshop <beginners> &amp; more', ['price' => 10, 'town' => 'Lille <center>']);
        $this->linkActivity($event, $activity);

        $this->logMember($this->dataAdherentOne());
        $this->book(id: null, data: ['event' => (string)$event, 'activities' => [(string)$activity]]);
        [$body] = $this->expectEmails([[$member, 'Your booking for Workshop <beginners> &amp; more']]);
        $this->assertStringContainsString('Your booking for Workshop <beginners> &amp; more is confirmed.', $body);
        $this->assertStringContainsString('Lille <center>', $body);
        $this->assertStringContainsString('Activities: Meal <vegan>', $body);
    }

    /**
     * Both members are told when a booking is given to someone else, who is then reminded
     */
    public function testMemberChange(): void
    {
        $member = $this->getMemberOne();
        $other = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $id = $this->insertBooking($event, $member->id, ['reminder_date' => date('Y-m-d')]);
        $data = ['event' => (string)$event, 'number_people' => '1'];

        $this->logSuperAdmin();
        $this->book($id, $data + ['member' => (string)$member->id, 'comment' => 'Anything']);
        $this->expectEmails([]);
        $this->assertNotNull($this->getBookingRow($id)['reminder_date']);

        $this->book($id, $data + ['member' => (string)$other->id]);
        $this->assertSame($other->id, (int)$this->getBookingRow($id)['id_adh']);
        $this->assertNull($this->getBookingRow($id)['reminder_date']);
        $this->assertSame(
            [[$member->getEmail()], [$other->getEmail()]],
            array_column($this->mailer->sent, 'recipients')
        );
        $this->assertStringContainsString('Your booking for Event has been cancelled', $this->mailer->sent[0]['subject']);
        $this->assertStringNotContainsString($this->mailer->sent[0]['subject'], $this->mailer->sent[1]['subject']);
        $this->mailer->sent = [];

        //so is a booking moved to another event
        $update = $this->zdb->update(EVENTS_PREFIX . \GaletteEvents\Booking::TABLE);
        $update->set(['reminder_date' => date('Y-m-d')])->where([\GaletteEvents\Booking::PK => $id]);
        $this->zdb->execute($update);
        $moved = $this->insertEvent('Other event');
        $this->book($id, ['event' => (string)$moved, 'member' => (string)$other->id]);
        $this->assertSame($moved, (int)$this->getBookingRow($id)['id_event']);
        $this->assertNull($this->getBookingRow($id)['reminder_date']);
        $this->assertCount(1, $this->mailer->sent);
    }

    /**
     * Attendees are told when dates or place change, and when event is removed
     */
    public function testEvents(): void
    {
        $member = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $past = $this->insertEvent('Past event', ['begin_date' => '2020-01-01', 'end_date' => '2020-01-02']);
        $booking = $this->insertBooking($event, $member->id, ['reminder_date' => date('Y-m-d')]);
        $this->insertBooking($past, $member->id);
        $data = [
            'id'            => (string)$event,
            'name'          => 'Renamed',
            'town'          => 'Lille',
            'begin_date'    => date('Y-m-d', strtotime('+10 days')),
            'end_date'      => date('Y-m-d', strtotime('+11 days')),
            'open'          => '1',
            'save'          => '1',
        ];
        $store = fn(array $change) => $this->post('events_storeevent_edit', ['id' => (string)$event], $change + $data);

        $this->logSuperAdmin();
        $store(['comment' => 'Anything']);
        $this->expectEmails([]);
        $store(['begin_date' => 'invalid']);
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw');
        $this->expectEmails([]);
        $this->assertNotNull($this->getBookingRow($booking)['reminder_date']);

        $store(['town' => 'Paris', 'begin_date' => date('Y-m-d', strtotime('+9 days'))]);
        [$body] = $this->expectEmails([[$member, 'Renamed: dates or place have changed']]);
        $this->assertStringContainsString('Paris', $body);
        $this->assertStringContainsString(date('Y-m-d', strtotime('+9 days')), $body);
        //member is reminded again
        $this->assertNull($this->getBookingRow($booking)['reminder_date']);

        $this->post('events_do_remove_event', ['id' => (string)$past], ['id' => (string)$past, 'confirm' => '1']);
        $this->expectEmails([]);
        $this->post('events_do_remove_event', ['id' => (string)$event], ['id' => (string)$event, 'confirm' => '1']);
        $this->expectEmails([[$member, 'Renamed has been cancelled']]);
    }

    /**
     * Nothing is sent once disabled, nor to members without email address
     */
    public function testDisabled(): void
    {
        $member = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $booking = $this->container->make(\GaletteEvents\Booking::class, ['args' => $this->insertBooking($event, $member->id)]);
        $notify = fn(): bool => $this->container->make(EventsNotifier::class)->notify(EventsNotifier::TEXT_BOOKED, $booking);

        $this->assertTrue($notify());
        $this->mailer->fail_on = [2];
        $this->assertFalse($notify());
        $this->expectLogEntry(Analog::WARNING, 'Event email "events_booked" for booking #' . $booking->getId() . ' has not been sent');
        $this->mailer->sent = [];
        $this->mailer->fail_on = [];

        $this->logSuperAdmin();
        $this->post('events_store_preferences', [], ['reminder_days' => '5']);
        $this->assertSame(5, $this->container->make(EventsPreferences::class)->getReminderDays());
        $this->assertFalse($notify());
        $this->post('events_store_preferences', [], ['notify_members' => '1', 'reminder_days' => '-1']);
        $this->assertFalse($this->container->make(EventsPreferences::class)->notifiesMembers());
        $body = (string)$this->app->handle($this->createRequest('events_preferences'))->getBody();
        $this->assertStringContainsString('value="5"', $body);

        $this->setRawPreference(EventsPreferences::NOTIFY_MEMBERS, value: true);
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->assertFalse($notify());
        $this->expectEmails([]);
    }

    /**
     * An email that cannot be written, because its event has been removed, is not sent
     */
    public function testEventRemoved(): void
    {
        $member = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $booking = $this->container->make(\GaletteEvents\Booking::class, ['args' => $this->insertBooking($event, $member->id)]);
        $delete = $this->zdb->delete(EVENTS_PREFIX . \GaletteEvents\Event::TABLE);
        $delete->where([\GaletteEvents\Event::PK => $event]);
        $this->zdb->execute($delete);

        $this->assertFalse($this->container->make(EventsNotifier::class)->notify(EventsNotifier::TEXT_EVENT_REMOVED, $booking));
        $this->expectLogEntry(Analog::WARNING, 'Event email "events_event_removed" for booking #' . $booking->getId() . ' has not been sent');
        $this->expectEmails([]);
    }

    /**
     * Attendees are reminded once, a few days before the event
     */
    public function testReminders(): void
    {
        $member = $this->getMemberOne();
        $other = $this->getMemberTwo();
        $in = fn(int $days): array => array_fill_keys(['begin_date', 'end_date'], date('Y-m-d', strtotime($days . ' days')));
        $yesterday = ['creation_date' => date('Y-m-d', strtotime('-1 day'))];
        $soon = $this->insertEvent('Soon', $in(2));
        $booking = $this->insertBooking($soon, $member->id, $yesterday);
        $this->insertBooking($soon, $other->id);
        $this->insertBooking($this->insertEvent('Today', $in(0)), $member->id, $yesterday);
        $this->insertBooking($this->insertEvent('Later', $in(3)), $member->id, $yesterday);

        $command = new CommandTester($this->container->make(Reminders::class, ['basepath' => GALETTE_ROOT]));
        $this->preferences->pref_galette_url = 'https://galette.example.org/';
        $this->setRawPreference(EventsPreferences::REMINDER_DAYS, 0);
        $this->assertSame(0, $command->execute([]));
        $this->assertStringContainsString('nothing was sent', $command->getDisplay());
        $this->setRawPreference(EventsPreferences::REMINDER_DAYS, 2);
        $this->assertSame(0, $command->execute([]));
        $this->assertStringContainsString('Events reminders sent: 1.', $command->getDisplay());
        [$body] = $this->expectEmails([[$member, 'Soon is coming soon']]);
        $this->assertStringContainsString(
            'https://galette.example.org' . $this->routeparser->urlFor('events_event_show', ['id' => (string)$soon]),
            $body
        );
        $this->assertStringNotContainsString('https://galette.example.org//', $body);
        $this->assertSame(date('Y-m-d'), $this->getBookingRow($booking)['reminder_date']);

        $this->assertSame(0, $command->execute([]));
        $this->expectEmails([]);
    }
}
