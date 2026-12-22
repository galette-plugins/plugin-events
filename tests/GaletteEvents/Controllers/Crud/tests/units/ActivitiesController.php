<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\Activity;
use GaletteEvents\tests\EventsFixtures;

/**
 * Activities controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ActivitiesController extends GaletteRoutingTestCase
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
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Count activities with given name
     *
     * @param string $name Activity name
     */
    private function countActivities(string $name): int
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Activity::TABLE);
        $select->where(['name' => $name]);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Post an activity
     *
     * @param array<string,string> $data Posted data
     */
    private function postActivity(array $data): \Psr\Http\Message\ResponseInterface
    {
        $request = $this->createRequest('events_storeactivity_add', [], 'POST')
            ->withParsedBody($data);
        return $this->app->handle($request);
    }

    /**
     * Visitors can neither create nor change activities
     */
    public function testVisitorCannotStoreActivity(): void
    {
        $id = $this->insertActivity('Dinner');

        $this->expectLogin($this->postActivity(['name' => 'Created by a visitor', 'active' => '1', 'comment' => '']));
        $this->expectLogin($this->postActivity(['id' => (string)$id, 'name' => 'Renamed by a visitor', 'comment' => '']));

        $this->assertSame(0, $this->countActivities('Created by a visitor'));
        $this->assertSame(0, $this->countActivities('Renamed by a visitor'));
        $this->assertSame(1, $this->countActivities('Dinner'));
    }

    /**
     * Members cannot create activities
     */
    public function testMemberCannotStoreActivity(): void
    {
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $this->expectAuthMiddlewareRefused($this->postActivity(['name' => 'Created by a member', 'active' => '1', 'comment' => '']));
        $this->assertSame(0, $this->countActivities('Created by a member'));
    }

    /**
     * Session keys do not collide with other plugins ones
     */
    public function testSessionKeysArePrefixed(): void
    {
        $this->logSuperAdmin();
        //plugin-activities stores its own entity under this key
        $this->session->activity = new \stdClass();

        $test_response = $this->app->handle($this->createRequest('events_activity_add'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
    }

    /**
     * Activities are removed from the posted id
     */
    public function testRemoveActivity(): void
    {
        $this->logSuperAdmin();
        $id = $this->insertActivity('Dinner');

        $request = $this->createRequest('events_do_remove_activity', [], 'POST')
            ->withParsedBody(['id' => (string)$id, 'confirm' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_activities')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertSame(0, $this->countActivities('Dinner'));
    }

    /**
     * Staff members list, display and store activities
     */
    public function testStaffManagesActivities(): void
    {
        $this->logSuperAdmin();
        $id = $this->insertActivity('Dinner');

        $test_response = $this->app->handle($this->createRequest('events_activities'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('Dinner', (string)$test_response->getBody());

        $test_response = $this->app->handle($this->createRequest('events_activity_edit', ['id' => (string)$id]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('value="Dinner"', (string)$test_response->getBody());

        $test_response = $this->postActivity(['name' => 'Lodging', 'active' => '1', 'comment' => '']);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('events_activities')]], $test_response->getHeaders());
        $this->assertSame(1, $this->countActivities('Lodging'));
        $this->expectNoLogEntry();
    }

    /**
     * Activities are ordered from columns headers
     */
    public function testOrder(): void
    {
        $this->logSuperAdmin();
        //ids are in another order than names
        foreach (['Dinner', 'Breakfast', 'Lodging'] as $name) {
            $this->insertActivity($name);
        }

        $args = ['option' => 'order', 'value' => (string)\GaletteEvents\Repository\Activities::ORDERBY_NAME];
        $orders = [];
        for ($i = 0; $i < 2; ++$i) {
            $test_response = $this->app->handle($this->createRequest('events_activities', $args));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            \Safe\preg_match_all('#/activity/edit/\d+">([^<]+)</a>#', (string)$test_response->getBody(), $matches);
            $orders[] = $matches[1];
        }

        //descending first, then the other way round when the same header is used again
        $this->assertSame([['Lodging', 'Dinner', 'Breakfast'], ['Breakfast', 'Dinner', 'Lodging']], $orders);

        $this->session->plugin_events_activities_filter->reinit();
    }

    /**
     * Unknown activities are reported, instead of showing an empty form
     */
    public function testUnknownActivity(): void
    {
        $this->logSuperAdmin();
        $id = $this->insertActivity('Dinner');
        $this->cleanEvents();

        $test_response = $this->app->handle($this->createRequest('events_activity_edit', ['id' => (string)$id]));
        $this->assertSame(['Location' => [$this->routeparser->urlFor('events_activities')]], $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['No activity #' . $id . '.']]);
        $this->expectNoLogEntry();
    }

    /**
     * Add an activity to an event, from activities list
     */
    public function testAttach(): void
    {
        $this->logSuperAdmin();
        $dinner = $this->insertActivity('Dinner');
        $lodging = $this->insertActivity('Lodging');
        $event = $this->insertEvent('Event');
        $linked = $this->insertEvent('Linked event');
        $past = $this->insertEvent('Past event', ['begin_date' => '2020-01-01', 'end_date' => '2020-01-01']);
        $this->linkActivity($linked, $dinner);
        $this->linkActivity($event, $lodging);

        $test_response = $this->app->handle($this->createRequest('events_activity_attach', ['id' => (string)$dinner]));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression('/<option[^>]* value="' . $event . '"/', $body);
        //no event is chosen by default
        $this->assertMatchesRegularExpression('/<option[^>]* value=""[^>]*>\s*Select an event/', $body);
        $this->assertStringNotContainsString('Linked event', $body);
        $this->assertStringNotContainsString('Past event', $body);

        $post = fn(int $activity, int $event) => $this->app->handle(
            $this->createRequest('events_do_activity_attach', ['id' => (string)$activity], 'POST')
                ->withParsedBody(['event' => (string)$event, 'required' => '1'])
        );
        foreach ([$linked, $past, $past + 100] as $refused) {
            $post($dinner, $refused);
            $this->expectFlashData(['error_detected' => ['Please choose an event from the list.']]);
        }
        $post($dinner + $lodging, $event);
        $this->expectFlashData(['error_detected' => ['This activity does not exist, or is not active.']]);

        $post($dinner, $event);
        $this->expectFlashData(['success_detected' => ['Activity has been attached to event.']]);
        $this->assertEquals([$lodging => Activity::YES, $dinner => Activity::REQUIRED], $this->getEventActivities($event));
        $this->expectNoLogEntry();
    }
}
