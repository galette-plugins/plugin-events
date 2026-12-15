<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\tests\units;

use Galette\Access\Roles;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\tests\EventsFixtures;

/**
 * Plugin routes access tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Routes extends GaletteRoutingTestCase
{
    use EventsFixtures;

    protected int $seed = 20261215213012;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        //permissions as system roles get them by default
        $this->grantToRole(Roles::STAFF, ['events:remove', 'events:booking-remove']);
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Routes are read from controllers attributes
     */
    public function testRoutesFromAttributes(): void
    {
        $names = [];
        foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
            if (str_starts_with($route->getPattern(), '/plugins/events/')) {
                $names[] = (string)$route->getName();
            }
        }

        //a new route is checked without any change here
        $this->assertGreaterThanOrEqual(36, count($names));
        foreach (['events_events', 'filter-eventslist', 'events_do_remove_event', 'event_bookings_export', 'events_feed', 'events_public'] as $name) {
            $this->assertContains($name, $names);
        }
    }

    /**
     * Removal routes follow events permissions, not Galette catch-all rule on routes containing "remove"
     */
    public function testRemovalPermissions(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $booking = $this->insertBooking($event, $member_one->id);

        $get = fn(string $route, int $id) => $this->app->handle($this->createRequest($route, ['id' => (string)$id]));
        $refused = function (\Psr\Http\Message\ResponseInterface $response): void {
            $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $response->getHeaders());
            $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        };

        //group managers do not remove events nor bookings of their groups
        $this->logMember($this->dataAdherentTwo());
        $refused($get('events_remove_event', $event));
        $refused($get('events_remove_booking', $booking));
        $this->login->logout();

        //staff members remove, unless their role does not allow them to
        $staff = $this->getStaffMember($member_one);
        $this->logMember($this->dataAdherentOne());
        $this->assertSame(200, $get('events_remove_event', $event)->getStatusCode());
        $this->assertSame(200, $get('events_remove_booking', $booking)->getStatusCode());
        $this->revokeFromRole(Roles::STAFF, 'events:remove');
        $refused($get('events_remove_event', $event));
        $this->assertSame(200, $get('events_remove_booking', $booking)->getStatusCode());
        $this->revokeFromRole(Roles::STAFF, 'events:booking-remove');
        $refused($get('events_remove_booking', $booking));
        $this->resetStaffStatus($staff, $member_two);
    }

    /**
     * Members do not manage activities
     */
    public function testActivitiesPermission(): void
    {
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $test_response = $this->app->handle($this->createRequest('events_activities'));
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
    }
}
