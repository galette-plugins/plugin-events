<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\tests\EventsFixtures;

/**
 * CSV controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvController extends GaletteRoutingTestCase
{
    use EventsFixtures;

    protected int $seed = 20260926101512;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        //group managers export, as they do by default
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Export bookings of an event
     *
     * @param int $event Event ID
     */
    private function exportEvent(int $event): string
    {
        $test_response = $this->app->handle(
            $this->createRequest('event_bookings_export', ['id' => (string)$event])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['text/csv'], $test_response->getHeader('Content-Type'));
        return (string)$test_response->getBody();
    }

    /**
     * Group managers export bookings on events of the groups they manage only
     */
    public function testManagerExportsManagedGroupsBookingsOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        //member two belongs to this one, but does not manage it
        $other = $this->createGroup('Other group', [], [$member_one, $member_two]);

        $managed_event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $other_event = $this->insertEvent('Other event', ['id_group' => $other->getId()]);
        $public_event = $this->insertEvent('Public event');
        foreach ([$managed_event, $other_event, $public_event] as $event) {
            $this->insertBooking($event, $member_one->id);
        }

        $this->logMember($this->dataAdherentTwo());
        $this->assertStringContainsString($member_one->email, $this->exportEvent($managed_event));
        $this->assertStringNotContainsString($member_one->email, $this->exportEvent($other_event));
        $this->assertStringNotContainsString($member_one->email, $this->exportEvent($public_event));
    }

    /**
     * Group managers export bookings as their role allows them to
     */
    public function testManagerExportsAsCoreAllows(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $this->insertBooking($event, $member_one->id);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);

        $this->logMember($this->dataAdherentTwo());
        foreach (['event_bookings_export' => ['id' => (string)$event], 'events_bookings_export' => []] as $route => $args) {
            $test_response = $this->app->handle($this->createRequest($route, $args, $args === [] ? 'POST' : 'GET'));
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('slash')]],
                $test_response->getHeaders()
            );
            $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
            $this->expectNoLogEntry();
        }
        $this->login->logout();

        //staff members export whatever group managers are allowed
        $staff = $this->getStaffMember($member_one);
        $this->logMember($this->dataAdherentOne());
        $this->assertStringContainsString($member_one->email, $this->exportEvent($event));
        $this->resetStaffStatus($staff, $member_two);
    }

    /**
     * Export reads bookings filters only from the session
     */
    public function testExportReadsBookingsFiltersOnly(): void
    {
        $this->logSuperAdmin();
        $this->session->filter_members = new \Galette\Filters\MembersList($this->preferences);

        $test_response = $this->app->handle(
            $this->createRequest('events_bookings_export', [], 'POST')
                ->withParsedBody(['session_var' => 'filter_members'])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['text/csv'], $test_response->getHeader('Content-Type'));
    }

    /**
     * Export of an unknown event is reported
     */
    public function testExportUnknownEvent(): void
    {
        $this->logSuperAdmin();
        $event = $this->insertEvent('Removed event');
        $this->cleanEvents();

        $test_response = $this->app->handle($this->createRequest('event_bookings_export', ['id' => (string)$event]));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'all'])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['No event #' . $event . '.']]);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings without a known payment method are exported
     */
    public function testExportUnknownPaymentMethod(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $this->insertBooking($event, $member_one->id, ['payment_method' => 0]);

        $this->logSuperAdmin();
        $this->assertStringContainsString($member_one->email, $this->exportEvent($event));
        $this->expectNoLogEntry();
    }

    /**
     * Payment state, booking date and comment are exported
     */
    public function testExportDetails(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $this->insertBooking($event, $member_one->id, [
            'is_paid'       => $this->zdb->isPostgres() ? 'true' : 1,
            'booking_date'  => '2026-02-03',
            'comment'       => 'Vegetarian'
        ]);
        $this->insertBooking($event, $member_two->id, ['booking_date' => '2026-02-04']);

        $this->logSuperAdmin();
        $lines = explode("\n", trim($this->exportEvent($event)));
        $this->assertCount(3, $lines);
        $this->assertStringEndsWith('"PAID";"BOOKING DATE";"COMMENT"', trim($lines[0]));
        sort($lines);
        $csv = implode("\n", $lines);
        $this->assertStringContainsString('"Yes";"2026-02-03";"Vegetarian"', $csv);
        $this->assertStringContainsString('"No";"2026-02-04";""', $csv);
    }
}
