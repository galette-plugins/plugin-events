<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\Booking;
use GaletteEvents\IO\PdfBookingsSheet;
use GaletteEvents\tests\EventsFixtures;

/**
 * PDF controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfController extends GaletteRoutingTestCase
{
    use EventsFixtures;

    protected int $seed = 20261219235512;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        //group managers print, as they do by default
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:print');
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Get the attendance sheet of an event
     *
     * @param int $event Event ID
     */
    private function getEventSheet(int $event): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle($this->createRequest('events_event_attendance', ['id' => (string)$event]));
    }

    /**
     * Get the attendance sheet of selected bookings, as the bookings list does
     *
     * @param array<int> $selected Bookings IDs
     */
    private function getSelectionSheet(array $selected): \Psr\Http\Message\ResponseInterface
    {
        $test_response = $this->app->handle(
            $this->createRequest('batch-eventslist', [], 'POST')->withParsedBody([
                'entries_sel'   => array_map(strval(...), $selected),
                'attendance'    => 'true',
            ])
        );
        if ($test_response->getStatusCode() !== 307) {
            return $test_response;
        }
        $this->assertSame(
            [$this->routeparser->urlFor('events_bookings_attendance') . '?session_var=plugin-events-attendance'],
            $test_response->getHeader('Location')
        );
        return $this->app->handle($this->createRequest('events_bookings_attendance', [], 'POST'));
    }

    /**
     * Assert response is a PDF file
     *
     * @param \Psr\Http\Message\ResponseInterface $test_response Response
     */
    private function expectPdf(\Psr\Http\Message\ResponseInterface $test_response): void
    {
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['application/pdf'], $test_response->getHeader('Content-type'));
        $this->assertStringStartsWith('%PDF-', (string)$test_response->getBody());
        $this->expectNoLogEntry();
    }

    /**
     * Group managers print sheets of events of the groups they manage only
     */
    public function testManagerPrintsManagedGroupsOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $managed_event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $public_event = $this->insertEvent('Public event');
        $managed_booking = $this->insertBooking($managed_event, $member_one->id);
        $public_booking = $this->insertBooking($public_event, $member_one->id);
        $own_booking = $this->insertBooking($public_event, $member_two->id);

        $this->logMember($this->dataAdherentTwo());
        $this->expectPdf($this->getEventSheet($managed_event));
        $this->expectPdf($this->getSelectionSheet([$managed_booking, $public_booking]));

        $test_response = $this->getEventSheet($public_event);
        $this->assertSame([$this->routeparser->urlFor('events_events')], $test_response->getHeader('Location'));
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to print attendance sheet of event #' . $public_event);

        foreach ([$public_booking, $own_booking] as $booking) {
            $test_response = $this->getSelectionSheet([$booking]);
            $this->assertSame(
                [$this->routeparser->urlFor('events_bookings', ['event' => 'guess'])],
                $test_response->getHeader('Location')
            );
            $this->assertCount(1, $this->flash_data['slimFlash']['error_detected']);
            $this->flash_data = [];
        }
        $this->expectNoLogEntry();
    }

    /**
     * Sheets require the permission to print members
     */
    public function testSheetsRequirePermission(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $this->insertBooking($event, $member_one->id);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:print');

        foreach ([$this->dataAdherentTwo(), $this->dataAdherentOne()] as $data) {
            $this->logMember($data);
            $test_response = $this->getEventSheet($event);
            $this->assertSame([$this->routeparser->urlFor('slash')], $test_response->getHeader('Location'));
            $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
            $this->login->logout();
        }
    }

    /**
     * Missing events, and events without booking, are reported
     */
    public function testNothingToPrint(): void
    {
        $this->logSuperAdmin();
        $event = $this->insertEvent('Event');

        $this->getEventSheet($event);
        $this->expectFlashData(['error_detected' => ['No booking has been found']]);
        $this->cleanEvents();
        $this->getEventSheet($event);
        $this->expectFlashData(['error_detected' => ['No event #' . $event . '.']]);

        $this->app->handle($this->createRequest('events_bookings_attendance', [], 'POST'));
        $this->expectFlashData(['error_detected' => ['No booking was selected, please check at least one.']]);
        $this->expectNoLogEntry();
    }

    /**
     * Each event has its own sheet, in chronological order, members are sorted by name
     */
    public function testSort(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $later = $this->insertEvent('Later', ['begin_date' => '2031-01-01', 'end_date' => '2031-01-01']);
        $sooner = $this->insertEvent('Sooner', ['begin_date' => '2030-01-01', 'end_date' => '2030-01-01']);
        $ids = [];
        foreach ([$later, $sooner] as $event) {
            foreach ([$member_two, $member_one] as $member) {
                $ids[] = $this->insertBooking($event, $member->id);
            }
        }

        $this->logSuperAdmin();
        $bookings = array_map(
            fn(int $id): Booking => $this->container->make(Booking::class, ['args' => $id]),
            $ids
        );
        $sheets = $this->container->make(PdfBookingsSheet::class)->sortBookings($bookings);
        $members = strcmp($member_one->sname, $member_two->sname) < 0
            ? [$member_one->id, $member_two->id]
            : [$member_two->id, $member_one->id];
        $this->assertSame(
            [[$sooner, $members], [$later, $members]],
            array_map(
                fn(array $sheet): array => [
                    $sheet[0]->getEventId(),
                    array_map(fn(Booking $booking): ?int => $booking->getMemberId(), $sheet)
                ],
                $sheets
            )
        );
        $this->expectPdf($this->getSelectionSheet($ids));
    }
}
