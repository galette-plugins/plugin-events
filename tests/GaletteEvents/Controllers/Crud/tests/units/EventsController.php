<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\Repository\Events;
use GaletteEvents\tests\EventsFixtures;
use Laminas\Db\Sql\Expression;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\strtotime;
use function Safe\json_decode;

/**
 * Events controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EventsController extends GaletteRoutingTestCase
{
    use EventsFixtures;

    protected int $seed = 20260926101512;
    protected bool $load_plugins = true;
    private string $instance_uuid;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->instance_uuid = $this->preferences->pref_instance_uuid;
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        $this->preferences->pref_galette_url = '';
        //iCalendar export generates the instance UUID, core tests expect the one they have, if any
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE)
            ->set(['val_pref' => $this->instance_uuid])
            ->where(['nom_pref' => 'pref_instance_uuid']);
        $this->zdb->execute($update);
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Post an event
     *
     * @param ?int                $id   Event ID, null to add a new one
     * @param array<string,mixed> $data Posted data
     */
    private function postEvent(?int $id, array $data): \Psr\Http\Message\ResponseInterface
    {
        if ($id === null) {
            $request = $this->createRequest('events_storeevent_add', [], 'POST');
        } else {
            $request = $this->createRequest('events_storeevent_edit', ['id' => (string)$id], 'POST');
            $data += ['id' => (string)$id];
        }
        return $this->app->handle($request->withParsedBody($data));
    }

    /**
     * Get values posted from event form
     *
     * @param array<string,mixed> $values Values to override
     *
     * @return array<string,mixed>
     */
    private function getFormValues(array $values = []): array
    {
        return $values + [
            'name'          => 'Event',
            'address'       => '',
            'zip'           => '',
            'town'          => 'Lille',
            'country'       => '',
            'comment'       => '',
            'color'         => '',
            'begin_date'    => date('Y-m-d', strtotime('+10 days')),
            'end_date'      => date('Y-m-d', strtotime('+11 days')),
            'open'          => '1',
        ];
    }

    /**
     * Calendar event description is HTML: values typed by users must be escaped
     */
    public function testCalendarDescriptionIsEscaped(): void
    {
        $this->getMemberOne();
        $event = $this->insertEvent(
            'Party <b>name</b>',
            [
                'town'      => '<b>Lille</b>',
                'comment'   => '<img src=x onerror=alert(1)>',
            ]
        );
        $this->linkActivity($event, $this->insertActivity('<script>alert(2)</script>'));
        $this->logMember($this->dataAdherentOne());

        $request = $this->createRequest(
            'ajax-events_calendar',
            query_params: [
                'start' => date('Y-m-d'),
                'end'   => date('Y-m-d', strtotime('+1 month')),
            ]
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());

        $events = json_decode((string)$test_response->getBody(), associative: true);
        $this->assertIsArray($events);
        $this->assertCount(1, $events);
        $description = $events[0]['description'];

        $this->assertStringContainsString('Party &lt;b&gt;name&lt;/b&gt;', $events[0]['popup']);
        $this->assertStringContainsString('&lt;b&gt;Lille&lt;/b&gt;', $events[0]['popup']);
        $this->assertStringNotContainsString('<img', $description);
        $this->assertStringNotContainsString('<script', $description);
        $this->assertStringNotContainsString('<b>', $description);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $description);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $description);
        $this->assertStringContainsString('&lt;b&gt;Lille&lt;/b&gt;', $description);
        //raw values stay raw in JSON, the script displays them as text
        $this->assertSame('Party <b>name</b>', $events[0]['name']);
        $this->assertSame('Party <b>name</b>', $events[0]['title']);
    }

    /**
     * Detaching an activity waits for the event to be stored, as attaching does
     */
    public function testDetachActivityWaitsForStore(): void
    {
        $this->logSuperAdmin();
        $dinner = $this->insertActivity('Dinner');
        $lodging = $this->insertActivity('Lodging');
        $event = $this->insertEvent('Event');
        $this->linkActivity($event, $dinner);
        $this->linkActivity($event, $lodging);

        $test_response = $this->postEvent($event, $this->getFormValues([
            'remove_activity'   => '1',
            'detach_activity'   => (string)$dinner,
            'activities_ids'    => [(string)$dinner, (string)$lodging],
            'activities_status' => ['1', '1'],
        ]));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_event_edit', ['id' => (string)$event])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'success_detected' => ['Activity has been detached from event.'],
            'warning_detected' => ['Do not forget to store the event'],
        ]);
        $this->assertSame([$dinner => 1, $lodging => 1], $this->getEventActivities($event));

        $this->postEvent($event, $this->getFormValues([
            'save'              => '1',
            'activities_ids'    => [(string)$lodging],
            'activities_status' => ['1'],
        ]));
        $this->expectFlashData(['success_detected' => ['Event has been modified.']]);
        $this->assertSame([$lodging => 1], $this->getEventActivities($event));
    }

    /**
     * Activities are attached to an event whose form is not complete yet
     */
    public function testAttachActivityOnIncompleteEvent(): void
    {
        $this->logSuperAdmin();
        $dinner = $this->insertActivity('Dinner');

        $test_response = $this->postEvent(
            id: null,
            data: $this->getFormValues([
                'name'              => '',
                'add_activity'      => '1',
                'attach_activity'   => (string)$dinner,
            ])
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_event_add')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'success_detected' => ['Activity has been attached to event.'],
            'warning_detected' => ['Do not forget to store the event'],
        ]);
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
        //form shows posted values, with the attached activity
        $test_response = $this->app->handle($this->createRequest('events_event_add'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="activities_ids[]" value="' . $dinner . '"', $body);
        $this->assertStringContainsString('value="Lille"', $body);
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
        $this->assertNull($this->session->form_values_events_event_new ?? null);

        //an unknown activity is not attached
        $this->postEvent(
            id: null,
            data: $this->getFormValues([
                'add_activity'      => '1',
                'attach_activity'   => (string)($dinner + 1000),
            ])
        );
        $this->expectFlashData(['error_detected' => ['Please choose an activity to add']]);
    }

    /**
     * Values posted on an event are not shown on another one
     */
    public function testPostedValuesStayOnTheirEvent(): void
    {
        $this->logSuperAdmin();
        $first = $this->insertEvent('First event');
        $second = $this->insertEvent('Second event');

        $this->postEvent($first, $this->getFormValues(['name' => 'Renamed', 'begin_date' => '', 'save' => '1']));
        $this->expectFlashData(['error_detected' => ['Begin date is mandatory']]);
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');

        $body = (string)$this->app->handle($this->createRequest('events_event_edit', ['id' => (string)$second]))->getBody();
        $this->assertStringContainsString('value="Second event"', $body);
        $this->assertStringNotContainsString('Renamed', $body);
        $this->expectNoLogEntry();
    }

    /**
     * Group managers cannot store events of groups they do not manage
     */
    public function testManagerCannotStoreOtherEvent(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->createGroup('Managed group', [$member_two]);
        $event = $this->insertEvent('Public event');
        $this->logMember($this->dataAdherentTwo());

        $test_response = $this->postEvent($event, $this->getFormValues(['name' => 'Changed', 'save' => '1']));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_events')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        //message comes in the language of the logged-in member
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to edit event #' . $event);
        $this->expectNoLogEntry();
    }

    /**
     * Storage errors are logged, and reported on the form
     */
    public function testStoreError(): void
    {
        $this->logSuperAdmin();
        //leave the test transaction: storage opens its own one, as it does outside of tests
        $this->zdb->connection->rollBack();

        //an unknown group breaks the foreign key
        $test_response = $this->postEvent(id: null, data: $this->getFormValues(['group' => '999999', 'save' => '1']));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_event_add')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['An error occurred while storing the event.']]);
        $this->expectLogEntry(Analog::ERROR, 'Query error');
        $this->expectLogEntry(Analog::ERROR, 'Unable to store event #new | ');
        $this->expectNoLogEntry();
    }

    /**
     * Past events stay open in their form, so storing them does not close them
     */
    public function testPastEventFormKeepsOpenFlag(): void
    {
        $this->logSuperAdmin();
        $event = $this->insertEvent(
            'Past event',
            ['begin_date' => date('Y-m-d', strtotime('-2 days')), 'end_date' => date('Y-m-d', strtotime('-1 day'))]
        );

        $test_response = $this->app->handle($this->createRequest('events_event_edit', ['id' => (string)$event]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(
            1,
            preg_match('@<input[^>]*id="open"[^>]*>@s', (string)$test_response->getBody(), $matches)
        );
        $this->assertStringContainsString(' checked', $matches[0]);
        $this->assertStringContainsString('value="1"', $matches[0]);
    }

    /**
     * Sub groups are listed with their full name, without HTML entities
     */
    public function testFormGroupsFullNames(): void
    {
        $this->logSuperAdmin();
        $parent = $this->createGroup('Parent group');
        $child = $this->container->make(\Galette\Entity\Group::class);
        $child->setName('Child group');
        $child->setParentGroup((int)$parent->getId());
        $this->assertTrue($child->store());

        $body = (string)$this->app->handle($this->createRequest('events_event_add'))->getBody();
        $this->assertMatchesRegularExpression(
            sprintf('|<option\s+value="%1$s"\s*>\s*Parent group / Child group\s*</option>|', $child->getId()),
            $body
        );
        $this->assertStringNotContainsString('&amp;raquo;', $body);
        $this->assertStringNotContainsString('&amp;nbsp;', $body);
    }

    /**
     * Staff members choose who can see an event, group managers choose one of their groups
     */
    public function testFormVisibility(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->createGroup('Managed group', [$member_two]);
        $event = $this->insertEvent('Public event', ['is_public' => true, 'begin_time' => '18:30', 'end_time' => '20:00']);

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest('events_event_edit', ['id' => (string)$event]))->getBody();
        $this->assertMatchesRegularExpression(
            '@<input type="radio" name="visibility" id="visibility_public" value="public"[^>]*checked="checked"/>@',
            $body
        );
        $this->assertDoesNotMatchRegularExpression('@id="visibility_(members|group)"[^>]*checked@', $body);
        $this->assertStringContainsString('id="group_field" class="field displaynone"', $body);
        $this->assertDoesNotMatchRegularExpression('@id="all_day"[^>]*checked@', $body);
        $this->assertMatchesRegularExpression('@<strong id="event_period">[^<]+ 18:30 – [^<]+ 20:00</strong>@', $body);
        $this->login->logout();

        $this->logMember($this->dataAdherentTwo());
        $body = (string)$this->app->handle($this->createRequest('events_event_add'))->getBody();
        $this->assertStringNotContainsString('name="visibility"', $body);
        $this->assertMatchesRegularExpression('@<select\s+name="group"\s+id="group"\s+required="required"@', $body);
        //new events last all day
        $this->assertMatchesRegularExpression('@id="all_day" value="1" checked="checked"@', $body);
    }

    /**
     * Calendar requires dates
     */
    public function testCalendarRequiresDates(): void
    {
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        foreach ([[], ['start' => 'soon', 'end' => 'later']] as $query) {
            $test_response = $this->app->handle($this->createRequest('ajax-events_calendar', query_params: $query));
            $this->assertSame(400, $test_response->getStatusCode());
            $this->assertSame('[]', (string)$test_response->getBody());
        }
        $this->expectNoLogEntry();
    }

    /**
     * Calendar tells which events can be edited
     */
    public function testCalendarCanEdit(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two]);
        $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $this->insertEvent('Public event');
        $this->logMember($this->dataAdherentTwo());

        $request = $this->createRequest(
            'ajax-events_calendar',
            query_params: [
                'start' => date('Y-m-d'),
                'end'   => date('Y-m-d', strtotime('+1 month')),
            ]
        );
        $events = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertIsArray($events);
        $can_edit = array_column($events, 'can_edit', 'name');
        ksort($can_edit);
        $this->assertSame(['Managed event' => true, 'Public event' => false], $can_edit);

        //links of the event modal come with the event
        $by_name = array_column($events, column_key: null, index_key: 'name');
        $managed_id = (string)$by_name['Managed event']['id_event'];
        $public_id = (string)$by_name['Public event']['id_event'];
        $this->assertSame(
            $this->routeparser->urlFor('events_event_edit', ['id' => $managed_id]),
            $by_name['Managed event']['edit_url']
        );
        $this->assertArrayNotHasKey('edit_url', $by_name['Public event']);
        $this->assertSame(
            $this->routeparser->urlFor('events_booking_add') . '?event=' . $public_id,
            $by_name['Public event']['booking_url']
        );
        $this->assertSame(
            $this->routeparser->urlFor('events_event_show', ['id' => $public_id]),
            $by_name['Public event']['show_url']
        );
    }

    /**
     * Removal confirmation page names the event
     */
    public function testRemovalTitle(): void
    {
        $this->logSuperAdmin();
        $event = $this->insertEvent('Party');

        $test_response = $this->app->handle($this->createRequest('events_remove_event', ['id' => (string)$event]));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = html_entity_decode((string)$test_response->getBody(), ENT_QUOTES);
        $this->assertStringContainsString("<title>Remove event 'Party' - ", $body);
    }

    /**
     * Calendar counts attendees of each event
     */
    public function testCalendarAttendees(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $paid = $this->zdb->isPostgres() ? 'true' : 1;
        $first = $this->insertEvent('First event');
        $this->insertBooking($first, $member_one->id, ['number_people' => 3, 'is_paid' => $paid]);
        $this->insertBooking($first, $member_two->id, ['number_people' => 2]);
        $this->insertEvent('Second event');
        //old bookings may have no number of persons
        $this->insertBooking($this->insertEvent('Old event'), $member_one->id, ['number_people' => new Expression('NULL')]);
        $this->logSuperAdmin();

        $request = $this->createRequest(
            'ajax-events_calendar',
            query_params: [
                'start' => date('Y-m-d'),
                'end'   => date('Y-m-d', strtotime('+1 month')),
            ]
        );
        $events = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertIsArray($events);
        $descriptions = array_column($events, 'description', 'name');
        $this->assertStringContainsString('<td>5 (3 paid)</td>', $descriptions['First event']);
        $this->assertStringContainsString('<td>0</td>', $descriptions['Second event']);
        $this->assertStringContainsString('<td>1 (0 paid)</td>', $descriptions['Old event']);
        $this->login->logout();

        //groups managers book for others as long as the event is open
        $group = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $this->insertEvent('Managed event', ['id_group' => $group->getId()]);
        $this->insertEvent('Closed event', ['id_group' => $group->getId(), 'is_open' => false]);
        $this->logMember($this->dataAdherentTwo());
        $events = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertIsArray($events);
        $labels = array_column($events, 'booking_label', 'name');
        $this->assertSame('New booking', $labels['Managed event']);
        $this->assertArrayNotHasKey('Closed event', $labels);
        $this->assertStringContainsString('<td>0</td>', array_column($events, 'description', 'name')['Closed event']);
    }

    /**
     * Calendar only proposes members what they can do, and does not tell them who paid
     */
    public function testCalendarMember(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->insertEvent('Open event');
        $this->insertEvent('Closed event', ['is_open' => false]);
        $full = $this->insertEvent('Full event', ['capacity' => 2]);
        $this->insertBooking($full, $member_two->id, ['number_people' => 2]);
        $booked = $this->insertEvent('Booked event', ['capacity' => 5]);
        $booking = $this->insertBooking($booked, $member_one->id, ['number_people' => 2]);
        $paid = $this->insertEvent('Paid event');
        $this->insertBooking($paid, $member_one->id, [
            'payment_amount'    => 10,
            'is_paid'           => $this->zdb->isPostgres() ? 'true' : 1
        ]);
        $this->logMember($this->dataAdherentOne());

        $request = $this->createRequest(
            'ajax-events_calendar',
            query_params: [
                'start' => date('Y-m-d'),
                'end'   => date('Y-m-d', strtotime('+1 month')),
            ]
        );
        $events = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertIsArray($events);
        $by_name = array_column($events, column_key: null, index_key: 'name');

        $this->assertSame('Book', $by_name['Open event']['booking_label']);
        $this->assertSame('Edit my booking', $by_name['Booked event']['booking_label']);
        $this->assertSame(
            $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$booking]),
            $by_name['Booked event']['booking_url']
        );
        foreach (['Closed event', 'Full event', 'Paid event'] as $name) {
            $this->assertArrayNotHasKey('booking_url', $by_name[$name]);
        }

        $this->assertStringContainsString('Event is closed', $by_name['Closed event']['popup']);
        $this->assertStringContainsString('Event is full', $by_name['Full event']['popup']);
        $this->assertStringContainsString('3 places left out of 5', $by_name['Booked event']['popup']);
        $this->assertStringContainsString('You have booked this event', $by_name['Booked event']['popup']);
        $this->assertStringNotContainsString('You have booked this event', $by_name['Full event']['popup']);
        foreach ($by_name as $event) {
            $this->assertArrayNotHasKey('attendees', $event);
            $this->assertArrayNotHasKey('paid_attendees', $event);
            $this->assertDoesNotMatchRegularExpression('#\\d paid#', $event['description']);
        }
    }

    /**
     * Unknown events are reported, instead of showing an empty form
     */
    public function testUnknownEvent(): void
    {
        $this->logSuperAdmin();
        $id = $this->insertEvent('Removed event');
        $this->cleanEvents();
        $expected = ['Location' => [$this->routeparser->urlFor('events_events')]];

        $test_response = $this->app->handle($this->createRequest('events_event_edit', ['id' => (string)$id]));
        $this->assertSame($expected, $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['No event #' . $id . '.']]);

        $test_response = $this->postEvent($id, $this->getFormValues(['save' => '1']));
        $this->assertSame($expected, $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['No event #' . $id . '.']]);

        $test_response = $this->app->handle($this->createRequest('events_remove_event', ['id' => (string)$id]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('<title>No event #' . $id . '. - ', (string)$test_response->getBody());
        $this->expectNoLogEntry();
    }

    /**
     * Events list shows events current user can see
     */
    public function testList(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $other = $this->createGroup('Other group', [], [$member_two]);
        $this->insertEvent('Public event');
        $this->insertEvent('Other group event', ['id_group' => $other->getId()]);

        $this->logMember($this->dataAdherentOne());
        $test_response = $this->app->handle($this->createRequest('events_events'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Public event', $body);
        $this->assertStringNotContainsString('Other group event', $body);
        $this->expectNoLogEntry();
        $this->login->logout();

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest('events_events'))->getBody();
        $this->assertStringContainsString('Public event', $body);
        $this->assertStringContainsString('Other group event', $body);
    }

    /**
     * Columns events can be ordered by, default one excepted
     *
     * @return array<string, array{int}>
     */
    public static function orderProvider(): array
    {
        return [
            'name' => [Events::ORDERBY_NAME],
            'town' => [Events::ORDERBY_TOWN],
        ];
    }

    /**
     * Events are ordered from columns headers
     *
     * @param int $order Column to order by
     */
    #[DataProvider('orderProvider')]
    public function testOrder(int $order): void
    {
        $this->logSuperAdmin();
        //dates are in another order than names and towns
        $this->insertEvent('Hiking', ['town' => 'Paris', 'begin_date' => date('Y-m-d')]);
        $this->insertEvent('Climbing', ['town' => 'Lille']);

        $args = ['option' => 'order', 'value' => (string)$order];
        $orders = [];
        for ($i = 0; $i < 2; ++$i) {
            $test_response = $this->app->handle($this->createRequest('events_events', $args));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            \Safe\preg_match_all('#/event/\d+">([^<]+)</a>#', (string)$test_response->getBody(), $matches);
            $orders[] = $matches[1];
        }

        //descending first, then the other way round when the same header is used again
        $this->assertSame([['Hiking', 'Climbing'], ['Climbing', 'Hiking']], $orders);

        $this->session->plugin_events_events_filter->reinit();
    }

    /**
     * Events list filters are stored in session
     */
    public function testFilter(): void
    {
        $this->logSuperAdmin();
        $filter = (fn(array $data): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('filter-eventslist', [], 'POST')->withParsedBody($data)
        ));

        $test_response = $filter(['nbshow' => '50']);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('events_events')]], $test_response->getHeaders());
        $this->assertSame(50, $this->session->plugin_events_events_filter->show);

        $filter(['clear_filter' => '1']);
        $this->assertSame((int)$this->preferences->pref_numrows, $this->session->plugin_events_events_filter->show);
    }

    /**
     * Calendar page loads its script
     */
    public function testCalendarPage(): void
    {
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $test_response = $this->app->handle($this->createRequest('events_calendar'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<div id=\'calendar\'></div>', $body);
        $this->assertStringContainsString('js/calendar.bundle.js', $body);
        $this->assertStringContainsString('<div class="ui small modal" id="calendar_event">', $body);

        //options are given as JSON, that cannot close the script element
        $this->assertSame(1, preg_match('#<script [^>]*id="calendar_options">(.+?)</script>#s', $body, $matches));
        $options = json_decode($matches[1], associative: true);
        $this->assertSame($this->routeparser->urlFor('ajax-events_calendar'), $options['dataurl']);
        $this->assertSame('Daily list', $options['buttons']['listDay']['text']);
        $this->assertSame('en-US', $options['locale']);
    }

    /**
     * Plugin pages load their script from a file, other pages do not
     */
    public function testScriptFile(): void
    {
        $this->logSuperAdmin();
        $this->linkActivity($this->insertEvent('Event'), $this->insertActivity('Dinner'));

        $body = (string)$this->app->handle($this->createRequest('events_event_add'))->getBody();
        $this->assertStringContainsString('events.js', $body);
        $this->assertStringNotContainsString('alert(', $body);
        $this->assertStringContainsString('aria-controls="attach_activity"', $body);

        //linked activities status are labelled
        $event = $this->insertEvent('Linked');
        $dinner = $this->insertActivity('Supper');
        $this->linkActivity($event, $dinner, \GaletteEvents\Activity::REQUIRED);
        $body = (string)$this->app->handle($this->createRequest('events_event_edit', ['id' => (string)$event]))->getBody();
        $this->assertMatchesRegularExpression('#<label\s+for="activities_status_' . $dinner . '"\s*>\s*Supper\s*</label>#', $body);
        $this->assertMatchesRegularExpression(
            '#<select\s+name="activities_status\[\]"\s+id="activities_status_' . $dinner . '"#',
            $body
        );
        $this->assertMatchesRegularExpression(
            '#<option\s+value="' . \GaletteEvents\Activity::REQUIRED . '"\s+selected="selected"#',
            $body
        );
        $this->assertStringNotContainsString('{$activity', $body);

        $body = (string)$this->app->handle($this->createRequest('dashboard'))->getBody();
        $this->assertStringNotContainsString('events.js', $body);
    }

    /**
     * Download an event, check it is refused as a missing one
     *
     * @param int  $event   Event ID
     * @param bool $allowed Is download expected to be allowed
     */
    private function assertDownload(int $event, bool $allowed): void
    {
        $test_response = $this->app->handle(
            $this->createRequest('events_event_ics', ['id' => (string)$event])
        );

        if ($allowed) {
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame(['text/calendar; charset=utf-8'], $test_response->getHeader('Content-Type'));
            $this->assertStringContainsString('attachment; filename="', $test_response->getHeaderLine('Content-Disposition'));
            $this->assertStringContainsString('UID:event-' . $event . '@', (string)$test_response->getBody());
        } else {
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('events_events')]],
                $test_response->getHeaders()
            );
            $this->expectFlashData(['error_detected' => [sprintf(_T('No event #%1$s.', 'events'), $event)]]);
        }
    }

    /**
     * Members download events they can see in the calendar only
     */
    public function testIcsDownload(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $own = $this->createGroup('Own group', [], [$member_one]);
        $other = $this->createGroup('Other group', [], [$member_two]);

        $public = $this->insertEvent('public', ['is_open' => false]);
        $own_event = $this->insertEvent('own group', ['id_group' => $own->getId()]);
        $other_event = $this->insertEvent('other group', ['id_group' => $other->getId()]);
        $booked_event = $this->insertEvent('booked other group', ['id_group' => $other->getId()]);
        $this->insertBooking($booked_event, $member_one->id);

        $this->logMember($this->dataAdherentOne());
        $this->assertDownload($public, allowed: true);
        $this->assertDownload($own_event, allowed: true);
        $this->assertDownload($booked_event, allowed: true);
        $this->assertDownload($other_event, allowed: false);
        $this->assertDownload($other_event + 100, allowed: false);
        $this->login->logout();

        $this->logSuperAdmin();
        $this->assertDownload($other_event, allowed: true);
        $this->login->logout();

        //visitors are sent to the login page
        $test_response = $this->app->handle(
            $this->createRequest('events_event_ics', ['id' => (string)$public])
        );
        $this->expectLogin($test_response);
    }

    /**
     * Get the calendar subscription of a member, as calendar applications do
     *
     * @param string $token Subscription token
     */
    private function getFeed(string $token): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle($this->createRequest('events_feed', ['token' => $token]));
    }

    /**
     * Set member active state
     *
     * @param int  $member Member ID
     * @param bool $active Active state
     */
    private function setActive(int $member, bool $active): void
    {
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE)
            ->set(['activite_adh' => $this->zdb->isPostgres() ? ($active ? 'true' : 'false') : (int)$active])
            ->where([\Galette\Entity\Adherent::PK => $member]);
        $this->zdb->execute($update);
    }

    /**
     * Members get, change and use their calendar subscription
     */
    public function testSubscription(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $other = $this->createGroup('Other group', [], [$member_two]);
        $this->insertEvent('Public event', ['begin_time' => '18:30', 'end_time' => '20:00']);
        $this->insertEvent('Other group event', ['id_group' => $other->getId()]);
        $feeds = new \GaletteEvents\Feeds($this->zdb);
        //instance URL cannot be guessed without request host
        $this->preferences->pref_galette_url = 'https://galette.test/';

        $this->logMember($this->dataAdherentOne());
        $body = (string)$this->app->handle($this->createRequest('events_calendar'))->getBody();
        $this->assertStringContainsString('id="calendar_subscribe"', $body);
        $this->assertStringContainsString($this->routeparser->urlFor('events_feed_subscribe'), $body);
        //help is there before any subscription, it gets the address from there too
        $this->assertStringContainsString('id="subscription_help"', $body);
        $this->assertStringContainsString('form="feed_subscribe"', $body);
        //no subscription until asked for
        $this->assertNull((new \GaletteEvents\Feeds($this->zdb))->getToken((int)$member_one->id));

        $test_response = $this->app->handle($this->createRequest('events_feed_subscribe', [], 'POST'));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_calendar') . '?subscription']],
            $test_response->getHeaders()
        );
        $token = $feeds->getToken((int)$member_one->id);
        $this->assertNotNull($token);

        //subscribing again keeps the address
        $this->app->handle($this->createRequest('events_feed_subscribe', [], 'POST'));
        $this->assertSame($token, $feeds->getToken((int)$member_one->id));

        $body = (string)$this->app->handle(
            $this->createRequest(
                route_name: 'events_calendar',
                route_args: [],
                method: 'GET',
                content_type: 'text/html',
                query_params: ['subscription' => '']
            )
        )->getBody();
        $url = 'galette.test' . $this->routeparser->urlFor('events_feed', ['token' => $token]);
        $this->assertStringContainsString('href="webcal://' . $url . '"', $body);
        $this->assertStringContainsString('value="https://' . $url . '"', $body);
        $this->assertStringContainsString('Your subscription address is ready.', $body);
        $this->assertStringContainsString('id="subscription_help_url" value="https://' . $url . '"', $body);
        $this->assertStringNotContainsString('id="feed_subscribe"', $body);
        $this->assertStringContainsString('id="feed_regenerate"', $body);
        //no reminder once seen
        $body = (string)$this->app->handle($this->createRequest('events_calendar'))->getBody();
        $this->assertStringNotContainsString('Your subscription address is ready.', $body);
        $this->login->logout();

        //calendar applications have no session
        $test_response = $this->getFeed($token);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['text/calendar; charset=utf-8'], $test_response->getHeader('Content-Type'));
        $ics = (string)$test_response->getBody();
        $this->assertStringContainsString('SUMMARY:Public event', $ics);
        $this->assertStringNotContainsString('Other group event', $ics);
        $this->assertStringContainsString('X-WR-CALNAME:', $ics);
        $this->assertStringContainsString('REFRESH-INTERVAL;VALUE=DURATION:PT1H', $ics);

        //unknown token and inactive member get the same answer
        $this->assertSame(404, $this->getFeed(str_repeat('a', 64))->getStatusCode());
        $this->setActive((int)$member_one->id, active: false);
        try {
            $this->assertSame(404, $this->getFeed($token)->getStatusCode());
        } finally {
            $this->setActive((int)$member_one->id, active: true);
        }

        //previous address no longer works once changed
        $this->logMember($this->dataAdherentOne());
        $test_response = $this->app->handle($this->createRequest('events_feed_regenerate', [], 'POST'));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_calendar') . '?subscription']],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => [_T(
            'Your subscription address has been changed: calendar applications subscribed to the previous one no longer get updates.',
            'events'
        )]]);
        $this->login->logout();
        $new = $feeds->getToken((int)$member_one->id);
        $this->assertNotSame($token, $new);
        $this->assertSame(404, $this->getFeed($token)->getStatusCode());
        $this->assertSame(200, $this->getFeed((string)$new)->getStatusCode());
    }

    /**
     * Calendar script gets subscription addresses, to open the calendar application at once
     */
    public function testSubscriptionFromScript(): void
    {
        $member_one = $this->getMemberOne();
        $this->preferences->pref_galette_url = 'https://galette.test/';
        $this->logMember($this->dataAdherentOne());

        $request = $this->createRequest('events_feed_subscribe', [], 'POST')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $token = (new \GaletteEvents\Feeds($this->zdb))->getToken((int)$member_one->id);
        $this->assertNotNull($token);
        $url = 'galette.test' . $this->routeparser->urlFor('events_feed', ['token' => $token]);
        $this->assertSame(
            ['https' => 'https://' . $url, 'webcal' => 'webcal://' . $url],
            json_decode((string)$test_response->getBody(), associative: true)
        );

        //same address when asked again
        $this->assertSame(
            ['https' => 'https://' . $url, 'webcal' => 'webcal://' . $url],
            json_decode((string)$this->app->handle($request)->getBody(), associative: true)
        );
        $this->login->logout();

        $this->logSuperAdmin();
        $this->assertSame(403, $this->app->handle($request)->getStatusCode());
    }

    /**
     * Superadmin is not a member, it has no subscription
     */
    public function testSuperAdminCannotSubscribe(): void
    {
        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest('events_calendar'))->getBody();
        $this->assertStringNotContainsString('id="calendar_subscribe"', $body);

        $test_response = $this->app->handle($this->createRequest('events_feed_subscribe', [], 'POST'));
        $this->assertSame(['Location' => [$this->routeparser->urlFor('events_calendar')]], $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
    }

    /**
     * Visitors cannot subscribe
     */
    public function testVisitorCannotSubscribe(): void
    {
        foreach (['events_feed_subscribe', 'events_feed_regenerate'] as $route) {
            $this->expectLogin($this->app->handle($this->createRequest($route, [], 'POST')));
        }
    }

    /**
     * Visitors get public events, and their calendar subscription, as public pages allow
     */
    public function testPublicEvents(): void
    {
        $public = $this->insertEvent(
            'Public event',
            [
                'is_public'     => true,
                'begin_date'    => '2031-03-14',
                'end_date'      => '2031-03-14',
                'comment'       => "First line\nSecond <b>line</b>",
                'town'          => '<b>Lille</b>',
                'capacity'      => 5
            ]
        );
        $this->insertEvent('Summed up event', ['is_public' => true, 'summary' => 'Short <i>presentation</i>']);
        $members = $this->insertEvent('Members event');
        $this->setRawPreference('pref_bool_publicpages', value: true);
        $this->setRawPreference('pref_events_publicpages_visibility_events', \Galette\Enums\PublicPageVisibility::Everyone->value);
        //instance URL cannot be guessed without request host
        $this->preferences->pref_galette_url = 'https://galette.test/';

        $test_response = $this->app->handle($this->createRequest('events_public'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Public event', $body);
        $this->assertStringNotContainsString('Members event', $body);
        $this->assertStringContainsString('First line<br />' . "\n" . 'Second &lt;b&gt;line&lt;/b&gt;', $body);
        //list shows the summary, or the beginning of the comment
        $this->assertStringContainsString('<p>Short &lt;i&gt;presentation&lt;/i&gt;</p>', $body);
        $this->assertStringContainsString('<p>First line Second &lt;b&gt;line&lt;/b&gt;</p>', $body);
        //calendar popup is escaped, and tells visitors nothing about bookings
        $template = $this->container->get(\Slim\Views\Twig::class)->fetch(
            '@PluginGaletteEvents/event_popup.html.twig',
            ['event' => $this->container->make(\GaletteEvents\Event::class, ['args' => $public])]
        );
        $this->assertStringContainsString('&lt;b&gt;Lille&lt;/b&gt;', $template);
        $this->assertStringNotContainsString('places left', $template);
        $this->assertStringNotContainsString('Event is open', $template);
        //events are grouped by month
        $this->assertStringContainsString('<h2 class="ui small dividing header public-events-month">March 2031</h2>', $body);
        $this->assertStringContainsString(
            'data-ics="' . $this->routeparser->urlFor('events_public_event_ics', ['id' => (string)$public]) . '"',
            $body
        );
        $this->assertStringContainsString(
            'href="webcal://galette.test' . $this->routeparser->urlFor('events_public_feed') . '"',
            $body
        );

        $test_response = $this->app->handle(
            $this->createRequest('events_public_event_ics', ['id' => (string)$public])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('SUMMARY:Public event', (string)$test_response->getBody());
        //other events cannot be told from missing ones
        foreach ([$members, 999999] as $id) {
            $test_response = $this->app->handle(
                $this->createRequest('events_public_event_ics', ['id' => (string)$id])
            );
            $this->assertSame(404, $test_response->getStatusCode());
        }

        $test_response = $this->app->handle($this->createRequest('events_public_feed'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['text/calendar; charset=utf-8'], $test_response->getHeader('Content-Type'));
        $ics = (string)$test_response->getBody();
        $this->assertStringContainsString('SUMMARY:Public event', $ics);
        $this->assertStringNotContainsString('Members event', $ics);

        //members only
        $this->setRawPreference(
            'pref_events_publicpages_visibility_events',
            \Galette\Enums\PublicPageVisibility::UpToDateMembers->value
        );
        foreach (['events_public', 'events_public_feed', 'events_public_event_ics'] as $route) {
            $test_response = $this->app->handle($this->createRequest($route, ['id' => (string)$public]));
            $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
            $this->expectFlashData(['error_detected' => ['Unauthorized']]);
        }
    }

    /**
     * Events list filters are stored in session, and shown again; a wrong date is reported
     */
    public function testFilterList(): void
    {
        $this->logSuperAdmin();
        $group = $this->createGroup('Filtered group');
        $this->insertEvent('Listed event', ['id_group' => $group->getId()]);
        $this->insertEvent('Hidden event');

        $filter = fn(array $post): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('filter-eventslist', [], 'POST')->withParsedBody($post)
        );
        $test_response = $filter([
            'name_filter'       => '<b>event',
            'group_filter'      => (string)$group->getId(),
            'open_filter'       => (string)\GaletteEvents\Repository\Events::FILTER_OPEN,
            'period_filter'     => (string)\GaletteEvents\Repository\Events::FILTER_UPCOMING,
            'start_date_filter' => 'yesterday',
            'end_date_filter'   => ''
        ]);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_events')]],
            $test_response->getHeaders()
        );
        $flash = $this->flash_data['slimFlash']['error_detected'] ?? [];
        $this->assertCount(1, $flash);
        $this->assertStringContainsString('Unknown date format', $flash[0]);
        $this->flash_data = [];

        $filters = $this->session->plugin_events_events_filter;
        $this->assertSame('<b>event', $filters->name_filter);
        $this->assertSame($group->getId(), $filters->group_filter);
        $this->assertNull($filters->raw_start_date_filter);
        $body = (string)$this->app->handle($this->createRequest('events_events'))->getBody();
        $this->assertStringContainsString('value="&lt;b&gt;event"', $body);

        $filter(['name_filter' => 'EVENT']);
        $test_response = $this->app->handle($this->createRequest('events_events'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Listed event', $body);
        $this->assertStringNotContainsString('Hidden event', $body);
        $this->assertMatchesRegularExpression('/id="open_filter_1" value="1" checked="checked"/', $body);

        $filter(['clear_filter' => '1']);
        $body = (string)$this->app->handle($this->createRequest('events_events'))->getBody();
        $this->assertStringContainsString('Hidden event', $body);
    }

    /**
     * Get an event page
     *
     * @param int $id Event ID
     */
    private function getEventPage(int $id): string
    {
        $test_response = $this->app->handle($this->createRequest('events_event_show', ['id' => (string)$id]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        return (string)$test_response->getBody();
    }

    /**
     * Event page is shown to those who can see the event; management to those who manage its bookings
     */
    public function testShow(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $other = $this->createGroup('Other group', [], [$member_two]);

        $event = $this->insertEvent('Managed <event>', [
            'id_group'  => $managed->getId(),
            'comment'   => 'Bring <b>water</b>',
            'zip'       => '59000'
        ]);
        $this->linkActivity($event, $this->insertActivity('Meal'), \GaletteEvents\Activity::REQUIRED);
        $this->linkActivity($event, $this->insertActivity('Not offered'), \GaletteEvents\Activity::NO);
        $closed = $this->insertEvent('Closed event', ['is_open' => false]);
        $managed_closed = $this->insertEvent('Closed managed event', ['is_open' => false, 'id_group' => $managed->getId()]);
        $hidden = $this->insertEvent('Other event', ['id_group' => $other->getId()]);

        $this->logMember($this->dataAdherentOne());
        $body = $this->getEventPage($event);
        $this->assertStringContainsString('Managed &lt;event&gt;', $body);
        $this->assertStringContainsString('Bring &lt;b&gt;water&lt;/b&gt;', $body);
        $this->assertStringContainsString('59000 Lille', $body);
        $this->assertStringContainsString('Meal', $body);
        $this->assertStringNotContainsString('Not offered', $body);
        $this->assertStringNotContainsString('id="event_management"', $body);
        $booking_url = $this->routeparser->urlFor('events_booking_add') . '?event=';
        $this->assertStringContainsString($booking_url . $event, $body);
        $this->assertStringNotContainsString($booking_url . $closed, $this->getEventPage($closed));

        //same answer for an event that is not visible, and for a missing one
        foreach ([$hidden, $hidden + 100] as $id) {
            $test_response = $this->app->handle($this->createRequest('events_event_show', ['id' => (string)$id]));
            $this->assertSame([$this->routeparser->urlFor('events_events')], $test_response->getHeader('Location'));
            $this->expectFlashData(['error_detected' => ['No event #' . $id . '.']]);
        }

        $booking = $this->insertBooking($event, $member_one->id, ['payment_amount' => 10, 'number_people' => 3]);
        $this->insertBooking($event, $member_two->id, [
            'payment_amount'    => 5,
            'is_paid'           => $this->zdb->isPostgres() ? 'true' : 1
        ]);
        $body = $this->getEventPage($event);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$booking]),
            $body
        );
        $this->assertStringNotContainsString($booking_url . $event, $body);
        $this->login->logout();

        //group manager
        $this->logMember($this->dataAdherentTwo());
        $body = $this->getEventPage($event);
        $this->assertStringContainsString('id="event_management"', $body);
        $this->assertMatchesRegularExpression('#1 / 2#', $body);
        $this->assertStringNotContainsString(
            $this->routeparser->urlFor('events_remove_event', ['id' => (string)$event]),
            $body
        );
        $this->assertStringNotContainsString('id="event_management"', $this->getEventPage($closed));
        //nor can they book closed events, even for members of their groups
        $body = $this->getEventPage($managed_closed);
        $this->assertStringContainsString('id="event_management"', $body);
        $this->assertStringNotContainsString($booking_url . $managed_closed, $body);
        $this->login->logout();

        $this->logSuperAdmin();
        $this->assertStringContainsString($booking_url . $managed_closed, $this->getEventPage($managed_closed));
        $this->login->logout();

        //visitors are sent to the login page; language of the last member remains after logout
        $this->i18n->changeLanguage('en_US');
        $this->expectLogin(
            $this->app->handle($this->createRequest('events_event_show', ['id' => (string)$closed]))
        );
    }

    /**
     * Town is optional: places are not displayed when there is none
     */
    public function testEventWithoutTown(): void
    {
        $this->logSuperAdmin();
        $this->postEvent(id: null, data: $this->getFormValues(['name' => 'Video call', 'town' => '', 'save' => '1']));
        $this->expectFlashData(['success_detected' => ['New event has been successfully added.']]);
        $id = $this->getIdByName(\GaletteEvents\Event::TABLE, \GaletteEvents\Event::PK, 'Video call');

        $this->assertStringNotContainsString('openstreetmap', $this->getEventPage($id));
        $ics = (string)$this->app->handle($this->createRequest('events_event_ics', ['id' => (string)$id]))->getBody();
        $this->assertStringContainsString('SUMMARY:Video call', $ics);
        $this->assertStringNotContainsString('LOCATION', $ics);

        $request = $this->createRequest('ajax-events_calendar')->withQueryParams([
            'start' => date('Y-m-d'),
            'end'   => date('Y-m-d', strtotime('+1 month')),
        ]);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('Video call', $body);
        $this->assertStringNotContainsString('Location:', $body);
        $this->expectNoLogEntry();
    }

    /**
     * Events are duplicated with their activities, but without their bookings
     */
    public function testDuplicate(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $dinner = $this->insertActivity('Dinner');
        $event = $this->insertEvent('Original', ['id_group' => $managed->getId(), 'comment' => 'To keep']);
        $other = $this->insertEvent('Not managed');
        $this->linkActivity($event, $dinner, \GaletteEvents\Activity::REQUIRED);
        $this->insertBooking($event, $member_one->id);

        $get = fn(int $id) => $this->app->handle($this->createRequest('events_event_duplicate', ['id' => (string)$id]));

        $this->logMember($this->dataAdherentTwo());
        $test_response = $get($event);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('action="' . $this->routeparser->urlFor('events_storeevent_add') . '"', $body);
        $this->assertMatchesRegularExpression('/name="id" id="id" value=""/', $body);
        $this->assertStringContainsString('value="Original"', $body);
        $this->assertStringContainsString('To keep', $body);
        $this->assertStringContainsString('name="activities_ids[]" value="' . $dinner . '"', $body);

        //events of other groups cannot be duplicated
        $test_response = $get($other);
        $this->assertNotSame(200, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to edit event #' . $other);

        //form is stored as a new event
        $this->postEvent(id: null, data: $this->getFormValues([
            'name'              => 'Copy',
            'group'             => (string)$managed->getId(),
            'activities_ids'    => [(string)$dinner],
            'activities_status' => [(string)\GaletteEvents\Activity::REQUIRED],
            'save'              => '1',
        ]));
        $this->assertArrayHasKey('success_detected', $this->flash_data['slimFlash']);
        $this->flash_data = [];
        $copy = $this->getIdByName(\GaletteEvents\Event::TABLE, \GaletteEvents\Event::PK, 'Copy');
        $this->assertSame([$dinner => \GaletteEvents\Activity::REQUIRED], $this->getEventActivities($copy));
        $this->assertSame(0, $this->countBookings($copy));
        $this->assertSame(1, $this->countBookings($event));
    }

    /**
     * An activity is created from event form by those who manage activities only
     */
    public function testCreateActivityFromEvent(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $count = function (): int {
            $select = $this->zdb->select(EVENTS_PREFIX . \GaletteEvents\Activity::TABLE);
            return $this->zdb->execute($select)->count();
        };
        $create = fn(string $name) => $this->postEvent(id: null, data: $this->getFormValues([
            'group'             => (string)$managed->getId(),
            'create_activity'   => '1',
            'new_activity'      => $name,
        ]));

        $this->logSuperAdmin();
        $create(' Climbing wall ');
        $this->expectFlashData([
            'success_detected' => ['Activity has been attached to event.'],
            'warning_detected' => ['Do not forget to store the event'],
        ]);
        $this->assertSame(1, $count());
        $id = $this->getIdByName(\GaletteEvents\Activity::TABLE, \GaletteEvents\Activity::PK, 'Climbing wall');
        $body = (string)$this->app->handle($this->createRequest('events_event_add'))->getBody();
        $this->assertStringContainsString('name="activities_ids[]" value="' . $id . '"', $body);
        $this->assertSame(1, $count());

        //existing one is used, and an empty name is refused
        $create('climbing WALL');
        $this->flash_data = [];
        $create('  ');
        $this->expectFlashData(['error_detected' => ['Please choose an activity to add']]);
        $this->assertSame(1, $count());

        //accents matter
        $create('Marche');
        $this->flash_data = [];
        $create('Marché');
        $this->flash_data = [];
        $this->assertSame(3, $count());
        $this->login->logout();

        $this->logMember($this->dataAdherentTwo());
        $create('Not allowed');
        $this->flash_data = [];
        $this->assertSame(3, $count());
    }
}
