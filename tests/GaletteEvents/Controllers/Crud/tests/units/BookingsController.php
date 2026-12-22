<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud\tests\units;

use Analog\Analog;
use Galette\Entity\PaymentType;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteEvents\Booking;
use GaletteEvents\Repository\Bookings;
use GaletteEvents\tests\EventsFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\preg_match_all;
use function Safe\strtotime;

/**
 * Bookings controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class BookingsController extends GaletteRoutingTestCase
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
        //group managers export but do not send mailings, as they do by default
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Get booking form
     *
     * @param int $id Booking ID
     */
    private function getBookingForm(int $id): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle($this->createRequest('events_booking_edit', ['id' => (string)$id]));
    }

    /**
     * Post a booking
     *
     * @param ?int                 $id   Booking ID, null to add a new one
     * @param array<string, mixed> $data Posted data
     */
    private function postBooking(?int $id, array $data): \Psr\Http\Message\ResponseInterface
    {
        if ($id === null) {
            $request = $this->createRequest('events_storebooking_add', [], 'POST');
        } else {
            $request = $this->createRequest('events_storebooking_edit', ['id' => (string)$id], 'POST');
            $data += ['id' => (string)$id];
        }
        return $this->app->handle($request->withParsedBody($data + [
            'booking_date'  => date('Y-m-d'),
            'number_people' => '1',
            'comment'       => '',
            'save'          => '1',
        ]));
    }

    /**
     * Assert access to a booking has been refused
     *
     * @param \Psr\Http\Message\ResponseInterface $test_response Response
     * @param int                                 $id            Booking ID
     */
    private function expectBookingRefused(\Psr\Http\Message\ResponseInterface $test_response, int $id): void
    {
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'all'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        //message comes in the language of the logged-in member
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to edit booking #' . $id);
        $this->expectNoLogEntry();
    }

    /**
     * Assert booking form is displayed
     *
     * @param \Psr\Http\Message\ResponseInterface $test_response Response
     */
    private function expectBookingForm(\Psr\Http\Message\ResponseInterface $test_response): void
    {
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('name="save"', (string)$test_response->getBody());
        $this->expectNoLogEntry();
    }

    /**
     * Get member of the only booking of an event
     *
     * @param int $event Event ID
     */
    private function getBookedMember(int $event): int
    {
        $this->assertSame(1, $this->countBookings($event));
        $select = $this->zdb->select(EVENTS_PREFIX . \GaletteEvents\Booking::TABLE);
        $select->where([\GaletteEvents\Event::PK => $event]);
        return (int)$this->zdb->execute($select)->current()['id_adh'];
    }

    /**
     * Assert new booking has been refused by validation
     *
     * @param \Psr\Http\Message\ResponseInterface $test_response Response
     * @param string                              $error         Expected error message
     * @param ?int                                $id            Booking ID, if it is not a new one
     */
    private function expectBookingInvalid(\Psr\Http\Message\ResponseInterface $test_response, string $error, ?int $id = null): void
    {
        $this->assertSame(
            ['Location' => [
                $id === null
                    ? $this->routeparser->urlFor('events_booking_add')
                    : $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$id])
            ]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => [$error]]);
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw attempting to edit/store a booking');
        $this->expectNoLogEntry();
    }

    /**
     * Visitors cannot list bookings
     */
    public function testVisitorCannotListBookings(): void
    {
        $member_one = $this->getMemberOne();
        $this->insertBooking($this->insertEvent('Public event'), $member_one->id);

        foreach (['all', 'guess'] as $event) {
            $request = $this->createRequest('events_bookings', ['event' => $event]);
            $this->expectLogin($this->app->handle($request));
        }
    }

    /**
     * Sub groups are listed with their full name in the groups filter
     */
    public function testListGroupsFullNames(): void
    {
        $this->logSuperAdmin();
        $parent = $this->createGroup('Parent group');
        $child = $this->container->make(\Galette\Entity\Group::class);
        $child->setName('Child group');
        $child->setParentGroup((int)$parent->getId());
        $this->assertTrue($child->store());

        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'all']))->getBody();
        $this->assertStringContainsString(
            sprintf('<option value="%1$s">Parent group / Child group</option>', $child->getId()),
            $body
        );
        $this->assertStringNotContainsString('&raquo;', $body);
    }

    /**
     * Members can neither display nor change bookings of other members
     */
    public function testMemberCannotEditOtherMemberBooking(): void
    {
        //member two speaks Catalan, member one gets messages in English
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Public event');
        $booking = $this->insertBooking($event, $member_two->id, ['comment' => 'Vegetarian']);

        $this->logMember($this->dataAdherentOne());
        $this->expectBookingRefused($this->getBookingForm($booking), $booking);
        $this->expectBookingRefused(
            $this->postBooking(
                $booking,
                [
                    'event'         => (string)$event,
                    'member'        => (string)$member_two->id,
                    'number_people' => '5',
                    'comment'       => 'Changed',
                ]
            ),
            $booking
        );

        $row = $this->getBookingRow($booking);
        $this->assertSame('Vegetarian', $row['comment']);
        $this->assertSame(1, (int)$row['number_people']);
    }

    /**
     * Members display and change their own bookings
     */
    public function testMemberEditsOwnBooking(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Public event');
        $booking = $this->insertBooking($event, $member_one->id);

        $this->logMember($this->dataAdherentOne());
        $this->expectBookingForm($this->getBookingForm($booking));

        $test_response = $this->postBooking($booking, ['event' => (string)$event, 'comment' => 'Changed']);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => (string)$event])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Booking has been modified.']]);
        $this->assertSame('Changed', $this->getBookingRow($booking)['comment']);
    }

    /**
     * Group managers display bookings on events of the groups they manage only
     */
    public function testManagerEditsBookingsOfManagedGroupsOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        //member two belongs to this one, but does not manage it
        $other = $this->createGroup('Other group', [], [$member_one, $member_two]);

        $managed_booking = $this->insertBooking(
            $this->insertEvent('Managed event', ['id_group' => $managed->getId()]),
            $member_one->id
        );
        $other_booking = $this->insertBooking(
            $this->insertEvent('Other event', ['id_group' => $other->getId()]),
            $member_one->id
        );
        $public_booking = $this->insertBooking($this->insertEvent('Public event'), $member_one->id);

        $this->logMember($this->dataAdherentTwo());
        $this->expectBookingForm($this->getBookingForm($managed_booking));
        $this->expectBookingRefused($this->getBookingForm($other_booking), $other_booking);
        $this->expectBookingRefused($this->getBookingForm($public_booking), $public_booking);
    }

    /**
     * Staff members display any booking
     */
    public function testStaffEditsAnyBooking(): void
    {
        $staff = $this->getStaffMember($this->getMemberOne());
        $member_two = $this->getMemberTwo();
        $group = $this->createGroup('Group', [], [$member_two]);
        $booking = $this->insertBooking(
            $this->insertEvent('Group event', ['id_group' => $group->getId()]),
            $member_two->id
        );

        $this->logMember($this->dataAdherentOne());
        $this->assertTrue($this->login->isStaff());
        $this->expectBookingForm($this->getBookingForm($booking));
        $this->resetStaffStatus($staff, $this->getMemberTwo());
    }

    /**
     * Members book for themselves, whatever member is posted
     */
    public function testMemberBooksForThemselvesOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Public event');

        $this->logMember($this->dataAdherentOne());
        $test_response = $this->postBooking(
            id: null,
            data: ['event' => (string)$event, 'member' => (string)$member_two->id]
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => (string)$event])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['New booking has been successfully added.']]);
        $this->assertSame($member_one->id, $this->getBookedMember($event));
    }

    /**
     * Group managers book members of the groups they manage, on events of those groups
     */
    public function testManagerBooksMembersOfManagedGroups(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $managed_event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $public_event = $this->insertEvent('Public event');

        $this->logMember($this->dataAdherentTwo());

        //a public event is not an event of a managed group
        $test_response = $this->postBooking(
            id: null,
            data: ['event' => (string)$public_event, 'member' => (string)$member_one->id]
        );
        $this->expectBookingInvalid(
            $test_response,
            _T('You can only book other members on events of groups you manage.', 'events')
        );
        $this->assertSame(0, $this->countBookings($public_event));

        //but group managers can still book for themselves
        $this->postBooking(
            id: null,
            data: ['event' => (string)$public_event, 'member' => (string)$member_two->id]
        );
        $this->flash_data = [];
        $this->assertSame($member_two->id, $this->getBookedMember($public_event));

        $this->postBooking(
            id: null,
            data: ['event' => (string)$managed_event, 'member' => (string)$member_one->id]
        );
        $this->expectFlashData(['success_detected' => [_T('New booking has been successfully added.', 'events')]]);
        $this->assertSame($member_one->id, $this->getBookedMember($managed_event));
    }

    /**
     * Group managers cannot book members out of the groups they manage
     */
    public function testManagerCannotBookOtherMembers(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two]);
        $this->createGroup('Other group', [], [$member_one, $member_two]);
        $managed_event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);

        $this->logMember($this->dataAdherentTwo());
        $test_response = $this->postBooking(
            id: null,
            data: ['event' => (string)$managed_event, 'member' => (string)$member_one->id]
        );
        $this->expectBookingInvalid($test_response, _T('- Please select a member from a group you manage.'));
        $this->assertSame(0, $this->countBookings($managed_event));
    }

    /**
     * Members book open events that are public or restricted to their groups
     */
    public function testMemberBooksVisibleOpenEventsOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $own_group = $this->createGroup('Own group', [], [$member_one]);
        $other_group = $this->createGroup('Other group', [], [$member_two]);

        $refused = [
            'closed'    => $this->insertEvent('Closed event', ['is_open' => false]),
            'past'      => $this->insertEvent(
                'Past event',
                ['begin_date' => date('Y-m-d', strtotime('-2 days')), 'end_date' => date('Y-m-d', strtotime('-1 day'))]
            ),
            'other'     => $this->insertEvent('Other group event', ['id_group' => $other_group->getId()]),
        ];
        $own_event = $this->insertEvent('Own group event', ['id_group' => $own_group->getId()]);

        $this->logMember($this->dataAdherentOne());
        foreach ($refused + ['unknown' => $own_event + 1000] as $event) {
            $this->expectBookingInvalid(
                $this->postBooking(id: null, data: ['event' => (string)$event]),
                'This event cannot be booked.'
            );
        }
        foreach ($refused as $event) {
            $this->assertSame(0, $this->countBookings($event));
        }

        $this->postBooking(id: null, data: ['event' => (string)$own_event]);
        $this->expectFlashData(['success_detected' => ['New booking has been successfully added.']]);
        $this->assertSame($member_one->id, $this->getBookedMember($own_event));
    }

    /**
     * Members do not change their bookings anymore once the event has been closed
     */
    public function testMemberKeepsBookingOfClosedEvent(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Closed event', ['is_open' => false]);
        $booking = $this->insertBooking($event, $member_one->id);

        $this->logMember($this->dataAdherentOne());
        $this->postBooking($booking, ['event' => (string)$event, 'comment' => 'Changed']);
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to edit booking #' . $booking);
        $this->assertSame('', (string)$this->getBookingRow($booking)['comment']);
    }

    /**
     * Staff members book closed events
     */
    public function testStaffBooksClosedEvent(): void
    {
        $staff = $this->getStaffMember($this->getMemberOne());
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Closed event', ['is_open' => false]);

        $this->logMember($this->dataAdherentOne());
        $this->postBooking(
            id: null,
            data: ['event' => (string)$event, 'member' => (string)$member_two->id]
        );
        $this->expectFlashData(['success_detected' => ['New booking has been successfully added.']]);
        $this->assertSame($member_two->id, $this->getBookedMember($event));
        $this->resetStaffStatus($staff, $member_two);
    }

    /**
     * Group managers run batch actions on bookings of the groups they manage only
     */
    public function testManagerBatchOnManagedGroupsBookingsOnly(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $other = $this->createGroup('Other group', [], [$member_one, $member_two]);
        $managed_booking = $this->insertBooking(
            $this->insertEvent('Managed event', ['id_group' => $managed->getId()]),
            $member_one->id
        );
        $other_booking = $this->insertBooking(
            $this->insertEvent('Other event', ['id_group' => $other->getId()]),
            $member_one->id
        );

        $this->logMember($this->dataAdherentTwo());
        $batch = function (array $selected): \Psr\Http\Message\ResponseInterface {
            $request = $this->createRequest('batch-eventslist', [], 'POST')->withParsedBody([
                'entries_sel'   => array_map(strval(...), $selected),
                'csv'           => '1',
            ]);
            return $this->app->handle($request);
        };

        $test_response = $batch([$other_booking]);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'guess'])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => [_T('No booking was selected, please check at least one.', 'events')]]);
        $this->assertFalse(isset($this->session->{'plugin-events-members'}));

        $test_response = $batch([$other_booking, $managed_booking]);
        $this->assertSame(307, $test_response->getStatusCode());
        $this->assertSame([$member_one->id], $this->session->{'plugin-events-members'}->selected);
    }

    /**
     * Group managers run exports and mailings as their role allows them to
     */
    public function testManagerBatchAsCoreAllows(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $booking = $this->insertBooking(
            $this->insertEvent('Managed event', ['id_group' => $managed->getId()]),
            $member_one->id
        );
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);

        $this->logMember($this->dataAdherentTwo());
        $batch = function (string $action) use ($booking): \Psr\Http\Message\ResponseInterface {
            $request = $this->createRequest('batch-eventslist', [], 'POST')->withParsedBody([
                'entries_sel'   => [(string)$booking],
                $action         => '1',
            ]);
            return $this->app->handle($request);
        };

        //without any of the permissions, the route itself is refused
        foreach (['mailing', 'csv', 'csvbooking', 'labels'] as $action) {
            $test_response = $batch($action);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('slash')]],
                $test_response->getHeaders(),
                $action
            );
            $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
            $this->expectNoLogEntry();
        }

        //each action requires its own permission
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        foreach (['csv', 'csvbooking', 'labels'] as $action) {
            $test_response = $batch($action);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'all'])]],
                $test_response->getHeaders(),
                $action
            );
            $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
            $this->expectLogEntry(Analog::WARNING, 'has tried to run "' . $action . '" batch action on bookings');
            $this->expectNoLogEntry();
        }

        $this->grantToRole(\Galette\Access\Roles::MANAGER, [...['member:export', 'member:print', 'group:export'], 'mailing:send']);
        $this->assertSame(
            [$this->routeparser->urlFor('mailing') . '?mailing_new=true'],
            $batch('mailing')->getHeader('Location')
        );
        $this->assertSame(307, $batch('csv')->getStatusCode());
    }

    /**
     * Bookings list of an event keeps the event in its pagination
     */
    public function testListPaginationKeepsEvent(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $this->insertBooking($event, $member_one->id);
        $this->insertBooking($event, $member_two->id);

        $this->logSuperAdmin();
        $filters = new \GaletteEvents\Filters\BookingsList($this->preferences);
        $filters->show = 1;
        $this->session->plugin_events_bookings_filter = $filters;

        $test_response = $this->app->handle($this->createRequest('events_bookings', ['event' => (string)$event]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor(
                'events_bookings',
                ['event' => (string)$event, 'option' => 'page', 'value' => '2']
            ) . '"',
            (string)$test_response->getBody()
        );
    }

    /**
     * Bookings list shows bookings current user can see
     */
    public function testList(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Public event');
        $booking = $this->insertBooking($event, $member_one->id);
        $this->insertBooking($event, $member_two->id);

        $this->logMember($this->dataAdherentOne());
        $test_response = $this->app->handle($this->createRequest('events_bookings', ['event' => 'all']));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringNotContainsString($member_two->sfullname, $body);
        //members edit their own bookings, but do not remove them
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$booking]) . '"',
            $body
        );
        $this->assertStringNotContainsString('/booking/remove/', $body);
        $this->expectNoLogEntry();

        //without any booking, there is no actions column
        $this->cleanEvents();
        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'all']))->getBody();
        $this->assertStringNotContainsString('actions_row', $body);
        $event = $this->insertEvent('Public event');
        $this->insertBooking($event, $member_one->id);
        $this->insertBooking($event, $member_two->id);
        $this->login->logout();

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => (string)$event]))->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringContainsString($member_two->sfullname, $body);
        $this->assertStringContainsString('actions_row', $body);
    }

    /**
     * Columns bookings can be ordered by, default one excepted
     *
     * @return array<string, array{int}>
     */
    public static function orderProvider(): array
    {
        return [
            'event'  => [Bookings::ORDERBY_EVENT],
            'member' => [Bookings::ORDERBY_MEMBER],
            'paid'   => [Bookings::ORDERBY_PAID],
        ];
    }

    /**
     * Bookings are ordered from columns headers
     *
     * @param int $order Column to order by
     */
    #[DataProvider('orderProvider')]
    public function testOrder(int $order): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->assertGreaterThan($member_one->name, $member_two->name);
        $this->logSuperAdmin();
        //dates are in another order than events, members and payments
        $this->insertBooking(
            $this->insertEvent('Hiking'),
            $member_two->id,
            [
                'booking_date'  => '2020-01-01',
                'is_paid'       => $this->zdb->isPostgres() ? 'true' : 1,
            ]
        );
        $this->insertBooking($this->insertEvent('Climbing'), $member_one->id);

        $args = ['event' => 'all', 'option' => 'order', 'value' => (string)$order];
        $orders = [];
        for ($i = 0; $i < 2; ++$i) {
            $test_response = $this->app->handle($this->createRequest('events_bookings', $args));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            \Safe\preg_match_all('#/event/edit/\d+">([^<]+)</a>#', (string)$test_response->getBody(), $matches);
            $orders[] = $matches[1];
        }

        //descending first, then the other way round when the same header is used again
        $this->assertSame([['Hiking', 'Climbing'], ['Climbing', 'Hiking']], $orders);

        $this->session->plugin_events_bookings_filter->reinit();
    }

    /**
     * Changing the event of a booking shows its activities, before the booking is stored
     */
    public function testChangeEventShowsItsActivities(): void
    {
        $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $dinner = $this->insertActivity('Dinner');
        $this->linkActivity($event, $dinner);
        $this->logMember($this->dataAdherentOne());

        $data = ['event' => (string)$event, 'booking_date' => date('Y-m-d'), 'number_people' => '1', 'comment' => ''];
        $test_response = $this->app->handle(
            $this->createRequest('events_storebooking_add', [], 'POST')->withParsedBody($data)
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_booking_add', ['action' => 'add'])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['warning_detected' => ['Do not forget to store the booking']]);
        $this->assertSame(0, $this->countBookings($event));

        $test_response = $this->app->handle($this->createRequest('events_booking_add'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('id="activity_' . $dinner . '"', (string)$test_response->getBody());
        $this->expectNoLogEntry();
    }

    /**
     * New bookings are dated from today
     */
    public function testNewBookingIsDatedToday(): void
    {
        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->createRequest('events_booking_add'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertMatchesRegularExpression(
            '/id="booking_date"[^>]* value="' . date('Y-m-d') . '"/',
            (string)$test_response->getBody()
        );
    }

    /**
     * Unknown bookings are reported, as well as events removed since they have been filtered
     */
    public function testUnknownBooking(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $id = $this->insertBooking($event, $member_one->id);
        $this->logSuperAdmin();

        //event is remembered in list filters
        $test_response = $this->app->handle($this->createRequest('events_bookings', ['event' => (string)$event]));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->cleanEvents();

        $expected = ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'all'])]];
        $this->assertSame($expected, $this->getBookingForm($id)->getHeaders());
        $this->expectFlashData(['error_detected' => ['No booking #' . $id . '.']]);

        $test_response = $this->app->handle($this->createRequest('events_bookings', ['event' => 'guess']));
        $this->assertSame($expected, $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['No event #' . $event . '.']]);
        $this->assertNull($this->session->plugin_events_bookings_filter->event_filter);

        $test_response = $this->app->handle($this->createRequest('events_bookings', ['event' => 'guess']));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
    }

    /**
     * Bookings list filters are stored in session
     */
    public function testFilter(): void
    {
        $this->logSuperAdmin();
        $event = $this->insertEvent('Event');
        $request = $this->createRequest('filter-bookingslist', ['event' => (string)$event], 'POST')->withParsedBody([
            'nbshow'                => '20',
            'paid_filter'           => (string)\GaletteEvents\Repository\Bookings::FILTER_PAID,
            'payment_type_filter'   => (string)\Galette\Entity\PaymentType::CASH,
            'event_filter'          => (string)$event,
            'group_filter'          => 'not a number',
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => (string)$event])]],
            $test_response->getHeaders()
        );

        $this->expectLogEntry(Analog::WARNING, 'Invalid value for group_filter');
        $filters = $this->session->plugin_events_bookings_filter;
        $this->assertSame(20, $filters->show);
        $this->assertEquals(\GaletteEvents\Repository\Bookings::FILTER_PAID, $filters->paid_filter);
        $this->assertEquals(\Galette\Entity\PaymentType::CASH, $filters->payment_type_filter);
        $this->assertEquals($event, $filters->event_filter);
        $this->assertNull($filters->group_filter);

        $request = $this->createRequest('filter-bookingslist', ['event' => (string)$event], 'POST')
            ->withParsedBody(['clear_filter' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => 'all'])]],
            $test_response->getHeaders()
        );
        $this->assertNull($this->session->plugin_events_bookings_filter->event_filter);
    }

    /**
     * Filtering on an event shows its bookings, and all bookings drop the event filter
     */
    public function testFilterOnEvent(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $other = $this->insertEvent('Other event');
        $this->insertBooking($event, $member_one->id);
        $this->insertBooking($other, $member_two->id);
        $this->logSuperAdmin();

        $request = $this->createRequest('filter-bookingslist', ['event' => 'all'], 'POST')
            ->withParsedBody(['event_filter' => (string)$event]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('events_bookings', ['event' => (string)$event])]],
            $test_response->getHeaders()
        );

        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'guess']))->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringNotContainsString($member_two->sfullname, $body);

        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'all']))->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringContainsString($member_two->sfullname, $body);
        $this->assertNull($this->session->plugin_events_bookings_filter->event_filter);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings list shows the total amount of listed bookings, form shows the currency
     */
    public function testListTotal(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $this->insertBooking($event, $member_one->id, ['payment_amount' => 12.5]);
        $booking = $this->insertBooking($event, $member_two->id, ['payment_amount' => 7]);
        $this->logSuperAdmin();
        $this->preferences->pref_currency = 'EUR';

        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => (string)$event]))->getBody();
        $this->assertStringContainsString('Found bookings total €19.50', $body);

        $body = (string)$this->app->handle($this->createRequest('events_booking_edit', ['id' => (string)$booking]))->getBody();
        $this->assertStringContainsString('name="amount" id="amount" value="7" aria-describedby="amount-currency"', $body);
        $this->assertStringContainsString('id="amount-currency">€</div>', $body);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings list shows checked activities, attendees total, and events with their dates
     */
    public function testListDetails(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent(
            'Yearly event',
            ['begin_date' => '2030-06-01', 'end_date' => '2030-06-01']
        );
        $dinner = $this->insertActivity('Dinner');
        $hiking = $this->insertActivity('Hiking');
        $this->linkActivity($event, $dinner);
        $this->linkActivity($event, $hiking);
        $booking = $this->insertBooking($event, $member_one->id, ['number_people' => 3]);
        $this->insertBooking($event, $member_two->id, ['number_people' => 2]);
        foreach ([$dinner => 1, $hiking => 0] as $activity => $checked) {
            $insert = $this->zdb->insert(EVENTS_PREFIX . 'activitiesbookings');
            $insert->values([
                \GaletteEvents\Booking::PK  => $booking,
                \GaletteEvents\Activity::PK => $activity,
                'checked'                   => $checked
            ]);
            $this->zdb->execute($insert);
        }

        $this->logSuperAdmin();
        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'all']))->getBody();
        $this->assertStringContainsString('>Yearly event (2030-06-01)</option>', $body);
        $this->assertMatchesRegularExpression('/data-col-label="Activities">\s*Dinner\s*<\/td>/', $body);
        $this->assertStringNotContainsString('Hiking', $body);
        $this->assertMatchesRegularExpression('/Attendees: 5\s/', $body);
        $this->expectNoLogEntry();
    }

    /**
     * Select bookings to be marked as paid, as the bookings list does
     *
     * @param array<int> $selected Bookings IDs
     */
    private function selectForPayment(array $selected): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest('batch-eventslist', [], 'POST')->withParsedBody([
                'entries_sel'   => array_map(strval(...), $selected),
                'payment'       => 'true',
            ])
        );
    }

    /**
     * Send the payment page
     *
     * @param int                $method  Payment type ID
     * @param array<int, string> $amounts Amounts shown on the page, by booking ID
     */
    private function postPayment(int $method, array $amounts = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest('events_do_bookings_payment', [], 'POST')->withParsedBody([
                'payment_method'    => (string)$method,
                'amounts'           => $amounts
            ])
        );
    }

    /**
     * Selected bookings are marked as paid; the ones without amount, or already paid, are left as is
     */
    public function testBatchPayment(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $other = $this->insertEvent('Other event');
        $due = $this->insertBooking($event, $member_one->id, ['payment_amount' => 12.5]);
        $free = $this->insertBooking($other, $member_one->id, ['payment_amount' => 0]);
        $no_amount = $this->insertBooking($event, $member_two->id, ['payment_amount' => null]);
        $paid = $this->insertBooking($other, $member_two->id, [
            'payment_amount'    => 8,
            'is_paid'           => $this->zdb->isPostgres() ? 'true' : 1,
            'payment_method'    => PaymentType::CASH
        ]);

        $this->logSuperAdmin();
        $test_response = $this->selectForPayment([$due, $free, $no_amount, $paid]);
        $this->assertSame(303, $test_response->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('events_bookings_payment')], $test_response->getHeader('Location'));

        $test_response = $this->app->handle($this->createRequest('events_bookings_payment'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('These bookings will be skipped', $body);
        $this->assertStringContainsString('12.5', $body);

        //payment type must exist
        $test_response = $this->postPayment(999999);
        $this->assertSame([$this->routeparser->urlFor('events_bookings_payment')], $test_response->getHeader('Location'));
        $this->expectFlashData(['error_detected' => ['Please select a payment type.']]);
        $this->assertFalse((bool)$this->getBookingRow($due)['is_paid']);

        $this->assertMatchesRegularExpression('/name="amounts\[' . $due . '\]" value="12.5"/', $body);
        $this->assertMatchesRegularExpression('/name="amounts\[' . $free . '\]" value="0"/', $body);

        $test_response = $this->postPayment(PaymentType::TRANSFER, [$due => '12.5', $free => '0']);
        $this->assertSame(
            [$this->routeparser->urlFor('events_bookings', ['event' => 'guess'])],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData([
            'success_detected' => ['2 bookings have been marked as paid.'],
            'warning_detected' => ['2 bookings have been skipped: already paid, without amount, or changed in the meantime.']
        ]);
        foreach ([$due, $free] as $id) {
            $row = $this->getBookingRow($id);
            $this->assertTrue((bool)$row['is_paid']);
            $this->assertSame(PaymentType::TRANSFER, (int)$row['payment_method']);
        }
        $this->assertFalse((bool)$this->getBookingRow($no_amount)['is_paid']);
        $this->assertSame(PaymentType::CASH, (int)$this->getBookingRow($paid)['payment_method']);

        //selection is used once
        $this->postPayment(PaymentType::TRANSFER, [$due => '12.5']);
        $this->expectFlashData(['error_detected' => ['No booking was selected, please check at least one.']]);

        //nothing left to pay
        $this->selectForPayment([$due, $no_amount]);
        $this->app->handle($this->createRequest('events_bookings_payment'));
        $this->expectFlashData(['error_detected' => ['Selected bookings are already paid, or have no amount.']]);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings are marked as paid by those who manage payments only
     */
    public function testBatchPaymentRequiresPermission(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $booking = $this->insertBooking(
            $this->insertEvent('Managed event', ['id_group' => $managed->getId()]),
            $member_one->id,
            ['payment_amount' => 10]
        );

        //member language is known once logged in
        $refused = fn(): array => ['error_detected' => [_T('You do not have permission for requested URL.')]];
        $this->logMember($this->dataAdherentTwo());
        $this->selectForPayment([$booking]);
        $this->expectFlashData($refused());
        $this->expectLogEntry(Analog::WARNING, 'has tried to run "payment" batch action');
        $this->app->handle($this->createRequest('events_bookings_payment'));
        $this->expectFlashData($refused());
        $this->postPayment(PaymentType::CASH, [$booking => '10']);
        $this->expectFlashData($refused());
        $this->assertFalse((bool)$this->getBookingRow($booking)['is_paid']);
    }

    /**
     * Only bookings shown on the payment page are paid, if they have not changed since
     */
    public function testBatchPaymentOfShownBookings(): void
    {
        $event = $this->insertEvent('Event');
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $shown = $this->insertBooking($event, $member_one->id, ['payment_amount' => 10]);
        $changed = $this->insertBooking($event, $member_two->id, ['payment_amount' => 20]);
        $removed = $this->insertBooking($this->insertEvent('Other event'), $member_one->id, ['payment_amount' => 5]);
        $hidden = $this->insertBooking($this->insertEvent('Third event'), $member_two->id, ['payment_amount' => 15]);

        $this->logSuperAdmin();
        $this->selectForPayment([$shown, $changed, $removed, $hidden]);

        //amount changed, and booking removed, after the page was displayed; another booking was not shown
        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set(['payment_amount' => 25, 'comment' => 'Changed'])->where([Booking::PK => $changed]);
        $this->zdb->execute($update);
        $delete = $this->zdb->delete(EVENTS_PREFIX . Booking::TABLE);
        $delete->where([Booking::PK => $removed]);
        $this->zdb->execute($delete);

        $this->postPayment(PaymentType::CHECK, [$shown => '10', $changed => '20', $removed => '5']);
        $this->expectFlashData([
            'success_detected' => ['1 booking has been marked as paid.'],
            'warning_detected' => ['2 bookings have been skipped: already paid, without amount, or changed in the meantime.']
        ]);
        $this->assertTrue((bool)$this->getBookingRow($shown)['is_paid']);
        $this->assertSame(PaymentType::CHECK, (int)$this->getBookingRow($shown)['payment_method']);
        $row = $this->getBookingRow($changed);
        $this->assertFalse((bool)$row['is_paid']);
        $this->assertSame('Changed', $row['comment']);
        $this->assertFalse((bool)$this->getBookingRow($hidden)['is_paid']);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings paid by someone else in the meantime are reported, even if the list only shows unpaid ones
     */
    public function testBatchPaymentOfFilteredList(): void
    {
        $event = $this->insertEvent('Event');
        $booking = $this->insertBooking($event, $this->getMemberOne()->id, ['payment_amount' => 10]);
        $meanwhile = $this->insertBooking($event, $this->getMemberTwo()->id, ['payment_amount' => 20]);

        $this->logSuperAdmin();
        $this->app->handle(
            $this->createRequest('filter-bookingslist', ['event' => 'all'], 'POST')
                ->withParsedBody(['paid_filter' => (string)\GaletteEvents\Repository\Bookings::FILTER_NOT_PAID])
        );
        $this->selectForPayment([$booking, $meanwhile]);

        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set(['is_paid' => $this->zdb->isPostgres() ? 'true' : 1])->where([Booking::PK => $meanwhile]);
        $this->zdb->execute($update);

        $this->postPayment(PaymentType::CHECK, [$booking => '10', $meanwhile => '20']);
        $this->expectFlashData([
            'success_detected' => ['1 booking has been marked as paid.'],
            'warning_detected' => ['1 booking has been skipped: already paid, without amount, or changed in the meantime.']
        ]);
        //list filters are left as is
        $body = (string)$this->app->handle($this->createRequest('events_bookings', ['event' => 'all']))->getBody();
        $this->assertStringContainsString('0 booking', $body);
        $this->expectNoLogEntry();
    }

    /**
     * Bookings changed or removed since they have been loaded are not marked as paid, nor overwritten
     */
    public function testMarkPaidSkipsStaleBookings(): void
    {
        $event = $this->insertEvent('Event');
        $stale = $this->insertBooking($event, $this->getMemberOne()->id, ['payment_amount' => 10]);
        $removed = $this->insertBooking($event, $this->getMemberTwo()->id, ['payment_amount' => 12]);
        $this->logSuperAdmin();

        $load = fn(int $id): Booking => $this->container->make(Booking::class, ['args' => $id]);
        $bookings = [$load($stale), $load($removed)];
        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set(['payment_amount' => 30, 'number_people' => 3])->where([Booking::PK => $stale]);
        $this->zdb->execute($update);
        $delete = $this->zdb->delete(EVENTS_PREFIX . Booking::TABLE);
        $delete->where([Booking::PK => $removed]);
        $this->zdb->execute($delete);

        $paid = $this->container->make(\GaletteEvents\Repository\Bookings::class)
            ->markPaid($bookings, PaymentType::CASH);
        $this->assertSame([], $paid);
        $row = $this->getBookingRow($stale);
        $this->assertFalse((bool)$row['is_paid']);
        $this->assertEquals(30, $row['payment_amount']);
        $this->assertSame(3, (int)$row['number_people']);
    }

    /**
     * Selected bookings are all marked as paid, or none of them
     */
    public function testBatchPaymentIsAtomic(): void
    {
        $event = $this->insertEvent('Event');
        $first = $this->insertBooking($event, $this->getMemberOne()->id, ['payment_amount' => 10]);
        $second = $this->insertBooking($event, $this->getMemberTwo()->id, ['payment_amount' => null]);
        $this->logSuperAdmin();

        $load = fn(int $id): Booking => $this->container->make(Booking::class, ['args' => $id]);
        try {
            $this->container->make(\GaletteEvents\Repository\Bookings::class)
                ->markPaid([$load($first), $load($second)], PaymentType::CASH);
            $this->fail('Booking without amount should not be marked as paid');
        } catch (\LogicException $e) {
            $this->assertSame('Booking #' . $second . ' cannot be marked as paid.', $e->getMessage());
        }
        $this->assertFalse((bool)$this->getBookingRow($first)['is_paid']);
    }

    /**
     * Ask to cancel a booking, then confirm
     *
     * @param int    $id     Booking ID
     * @param string $method GET or POST
     */
    private function cancelBooking(int $id, string $method = 'POST'): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle($this->createRequest(
            $method === 'POST' ? 'events_do_cancel_booking' : 'events_cancel_booking',
            ['id' => (string)$id],
            $method
        ));
    }

    /**
     * Members cancel their own bookings, while they can be changed
     */
    public function testCancel(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $true = $this->zdb->isPostgres() ? 'true' : 1;
        $event = $this->insertEvent('Event');
        $closed = $this->insertEvent('Closed event', ['is_open' => false]);
        $past = $this->insertEvent('Past event', [
            'begin_date'    => date('Y-m-d', strtotime('-2 days')),
            'end_date'      => date('Y-m-d', strtotime('-1 day'))
        ]);
        $paid_event = $this->insertEvent('Paid event');

        $own = $this->insertBooking($event, $member_one->id);
        $refused = [
            'other member'  => $this->insertBooking($event, $member_two->id),
            'closed'        => $this->insertBooking($closed, $member_one->id),
            'past'          => $this->insertBooking($past, $member_one->id),
            'paid'          => $this->insertBooking($paid_event, $member_one->id, ['is_paid' => $true, 'payment_amount' => 10]),
        ];
        $refused['missing'] = max($refused) + 100;

        $this->logMember($this->dataAdherentOne());
        $error = ['error_detected' => ['This booking cannot be cancelled: it is not yours, it has been paid, or event is closed.']];
        foreach ($refused as $reason => $id) {
            foreach (['GET', 'POST'] as $method) {
                $test_response = $this->cancelBooking($id, $method);
                $this->assertSame(
                    [$this->routeparser->urlFor('events_my_bookings')],
                    $test_response->getHeader('Location'),
                    $reason
                );
                $this->expectFlashData($error);
            }
        }
        foreach ([[$event, 2], [$closed, 1], [$past, 1], [$paid_event, 1]] as [$id, $count]) {
            $this->assertSame($count, $this->countBookings($id));
        }

        $test_response = $this->cancelBooking($own, 'GET');
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('Cancel my booking on Event', (string)$test_response->getBody());
        $this->assertSame(2, $this->countBookings($event));

        $this->cancelBooking($own);
        $this->expectFlashData(['success_detected' => ['Your booking has been cancelled.']]);
        $this->assertSame(1, $this->countBookings($event));
        $this->expectNoLogEntry();

        $select = $this->zdb->select(\Galette\Core\History::TABLE);
        $select->where(['action_log' => 'Booking cancelled']);
        $this->assertCount(1, $this->zdb->execute($select));
    }

    /**
     * A booking that is paid while its member cancels it is kept
     */
    public function testCancelPaidMeanwhile(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $id = $this->insertBooking($event, $member_one->id, ['payment_amount' => 10]);
        $this->logMember($this->dataAdherentOne());

        $booking = $this->container->make(Booking::class, ['args' => $id]);
        $this->assertTrue($booking->canCancel($this->login));
        $this->container->make(Booking::class, ['args' => $id])->markPaid(PaymentType::CASH)->store();
        $this->assertFalse($booking->cancel());
        $this->assertSame(1, $this->countBookings($event));
    }

    /**
     * A booking that is given to another member while its former member cancels it is kept
     */
    public function testCancelGivenMeanwhile(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $id = $this->insertBooking($event, $member_one->id);
        $this->logMember($this->dataAdherentOne());

        $booking = $this->container->make(Booking::class, ['args' => $id]);
        $this->assertTrue($booking->canCancel($this->login));
        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set([\Galette\Entity\Adherent::PK => $member_two->id])->where([Booking::PK => $id]);
        $this->zdb->execute($update);
        $this->assertFalse($booking->cancel());
        $this->assertSame(1, $this->countBookings($event));
    }

    /**
     * Members see whether their bookings are paid, even free ones
     */
    public function testMyBookingsPaymentState(): void
    {
        $member_one = $this->getMemberOne();
        $this->insertBooking($this->insertEvent('Free event'), $member_one->id, [
            'payment_amount'    => 0,
            'is_paid'           => $this->zdb->isPostgres() ? 'true' : 1
        ]);
        $this->insertBooking($this->insertEvent('Event without amount'), $member_one->id, ['payment_amount' => null]);
        $this->logMember($this->dataAdherentOne());

        $body = (string)$this->app->handle($this->createRequest('events_my_bookings'))->getBody();
        $this->assertSame(1, preg_match_all('/>\s*' . preg_quote(_T('Paid', 'events'), '/') . '\s*</', $body));
        $this->assertStringNotContainsString(_T('Not paid', 'events'), $body);
    }

    /**
     * Members edit their bookings as long as event is open and booking is not paid; managers are not restricted
     */
    public function testOwnerEditsWhileChangeable(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $open = $this->insertEvent('Open event', ['id_group' => $managed->getId()]);
        $closed = $this->insertEvent('Closed event', ['id_group' => $managed->getId(), 'is_open' => false]);
        $changeable = $this->insertBooking($open, $member_one->id, ['booking_date' => '2026-01-02']);
        $frozen = $this->insertBooking($closed, $member_one->id);

        $this->logMember($this->dataAdherentOne());
        $edit = fn(int $id) => $this->app->handle($this->createRequest('events_booking_edit', ['id' => (string)$id]));
        $this->assertSame(200, $edit($changeable)->getStatusCode());

        //posted date is ignored
        $this->app->handle(
            $this->createRequest('events_storebooking_edit', ['id' => (string)$changeable], 'POST')->withParsedBody([
                'id'            => (string)$changeable,
                'event'         => (string)$open,
                'booking_date'  => '2020-12-25',
                'number_people' => '4',
                'save'          => '1'
            ])
        );
        $this->expectFlashData(['success_detected' => ['Booking has been modified.']]);
        $row = $this->getBookingRow($changeable);
        $this->assertSame('2026-01-02', $row['booking_date']);
        $this->assertSame(4, (int)$row['number_people']);

        $this->assertNotSame(200, $edit($frozen)->getStatusCode());
        $this->expectFlashData(['error_detected' => [_T('You do not have permission for requested URL.')]]);
        $this->expectLogEntry(Analog::WARNING, 'has tried to edit booking #' . $frozen);

        $body = (string)$this->app->handle($this->createRequest('events_my_bookings'))->getBody();
        $url = fn(string $route, int $id): string => $this->routeparser->urlFor($route, ['id' => (string)$id]);
        $this->assertStringContainsString($url('events_booking_edit', $changeable), $body);
        $this->assertStringContainsString($url('events_cancel_booking', $changeable), $body);
        //actions are in the menu of the row, only when there are some
        $this->assertSame(1, substr_count($body, 'row-actions-menu'));
        $this->assertStringContainsString('Closed event', $body);
        $this->assertStringNotContainsString($url('events_booking_edit', $frozen), $body);
        $this->assertStringNotContainsString($url('events_cancel_booking', $frozen), $body);
        $this->login->logout();

        $this->logMember($this->dataAdherentTwo());
        $this->assertSame(200, $edit($frozen)->getStatusCode());
        $this->assertStringNotContainsString(
            'Closed event',
            (string)$this->app->handle($this->createRequest('events_my_bookings'))->getBody()
        );
    }

    /**
     * Activities of an event are given to those who can see it
     */
    public function testActivitiesOfEvent(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event');
        $dinner = $this->insertActivity('Dinner');
        $this->linkActivity($event, $dinner);
        $hidden = $this->insertEvent(
            'Other group event',
            ['id_group' => $this->createGroup('Other group', [], [$member_two])->getId()]
        );

        $this->logMember($this->dataAdherentOne());
        $get = fn(int $id) => $this->app->handle($this->createRequest('ajax-events_booking_activities', ['id' => (string)$id]));
        $test_response = $get($event);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="activity_' . $dinner . '"', $body);
        $this->assertStringNotContainsString('<html', $body);
        $this->assertSame(404, $get($hidden)->getStatusCode());
        $this->assertSame(404, $get($hidden + 100)->getStatusCode());

        //nor does the form tell anything about an event that is not visible, or missing
        $secret = $this->insertActivity('Secret activity');
        $this->linkActivity($hidden, $secret);
        $form = function (?int $id): string {
            $request = $this->createRequest('events_booking_add');
            $test_response = $this->app->handle($id === null ? $request : $request->withQueryParams(['event' => (string)$id]));
            $this->assertSame(200, $test_response->getStatusCode());
            return (string)$test_response->getBody();
        };
        $this->assertStringContainsString('id="activity_' . $dinner . '"', $form($event));
        $this->assertStringNotContainsString('id="activity_', $form($hidden));
        $this->assertStringNotContainsString('id="activity_', $form($hidden + 100));

        $this->app->handle(
            $this->createRequest('events_storebooking_add', [], 'POST')
                ->withParsedBody(['event' => (string)$hidden, 'number_people' => '1', 'save' => '1'])
        );
        $this->assertSame(['This event cannot be booked.'], $this->flash_data['slimFlash']['error_detected']);
        $this->flash_data = [];
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw');
        $this->assertStringNotContainsString('id="activity_', $form(null));
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been threw');
    }

    /**
     * Members book the places that are left, those who manage bookings can exceed them
     */
    public function testCapacity(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two], [$member_one]);
        $event = $this->insertEvent('Event', ['id_group' => $managed->getId(), 'capacity' => 4]);
        $over = $this->insertEvent('Deadline is over', [
            'id_group'          => $managed->getId(),
            'booking_deadline'  => date('Y-m-d', strtotime('-1 day'))
        ]);
        $post = fn(?int $id, int $people, array $data = []) => $this->postBooking(
            id: $id,
            data: $data + ['event' => (string)$event, 'number_people' => (string)$people]
        );

        $this->logMember($this->dataAdherentOne());
        $this->expectBookingInvalid($post(null, 5), 'There are only 4 places left on this event.');
        $this->expectBookingInvalid($post(null, 1, ['event' => (string)$over]), 'This event cannot be booked.');
        //places left are not told for an event that is not visible
        $hidden = $this->insertEvent('Hidden', ['id_group' => $this->createGroup('Other group')->getId(), 'capacity' => 4]);
        $this->expectBookingInvalid($post(null, 5, ['event' => (string)$hidden]), 'This event cannot be booked.');
        $post(null, 3);
        $this->expectFlashData(['success_detected' => ['New booking has been successfully added.']]);
        $booking = $this->container->make(Bookings::class)->getMemberBookings($member_one->id)[0];
        //places already booked are not counted twice
        $post($booking->getId(), 4);
        $this->expectFlashData(['success_detected' => ['Booking has been modified.']]);
        $this->expectBookingInvalid($post($booking->getId(), 5), 'There are only 4 places left on this event.', $booking->getId());
        $this->login->logout();

        $this->logMember($this->dataAdherentTwo());
        $post(null, 2, ['member' => (string)$member_two->id]);
        $this->expectFlashData([
            'success_detected' => [_T('New booking has been successfully added.', 'events')],
            'warning_detected' => [_T('There are more attendees than the event allows.', 'events')]
        ]);
        $this->assertSame(2, $this->countBookings($event));
        $this->login->logout();

        //event is over its capacity: booking can still be changed, without taking more places
        $this->logMember($this->dataAdherentOne());
        $post($booking->getId(), 4, ['comment' => 'Changed']);
        $this->assertSame('Changed', $this->getBookingRow((int)$booking->getId())['comment']);
        $this->flash_data = [];
        $this->expectBookingInvalid($post($booking->getId(), 5), 'There are only 4 places left on this event.', $booking->getId());
    }

    /**
     * Places are counted again when the booking is stored
     */
    public function testPlacesTakenMeanwhile(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event', ['capacity' => 1]);
        $this->logMember($this->dataAdherentOne());

        $booking = $this->container->make(Booking::class);
        $this->assertTrue($booking->check(['event' => (string)$event, 'number_people' => '1']), implode(', ', $booking->getErrors()));
        $this->insertBooking($event, $member_two->id);
        try {
            $booking->store();
            $this->fail('Booking should not be stored');
        } catch (\GaletteEvents\FullEventException $e) {
            $this->assertSame('Event is full, it cannot be booked anymore.', $e->getMessage());
        }
        $this->assertNull($booking->getId());
        $this->assertSame(1, $this->countBookings($event));
        $this->assertSame([], $this->container->make(Bookings::class)->getMemberBookings($member_one->id));
    }

    /**
     * Places a booking takes are read again when it is stored, not taken from when it has been loaded
     */
    public function testPlacesReleasedMeanwhile(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $event = $this->insertEvent('Event', ['capacity' => 4]);
        $id = $this->insertBooking($event, $member_one->id, ['number_people' => 4]);
        $this->logMember($this->dataAdherentOne());

        $booking = $this->container->make(Booking::class, ['args' => $id]);
        //places released, and taken by another member, after the booking has been loaded
        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set(['number_people' => 1])->where([Booking::PK => $id]);
        $this->zdb->execute($update);
        $this->insertBooking($event, $member_two->id, ['number_people' => 3]);

        try {
            $booking->store();
            $this->fail('Booking should not be stored');
        } catch (\GaletteEvents\FullEventException $e) {
            $this->assertSame('There is only 1 place left on this event.', $e->getMessage());
        }
        $this->assertSame(1, (int)$this->getBookingRow($id)['number_people']);

        //unchanged places are kept, even if capacity is exceeded
        $update = $this->zdb->update(EVENTS_PREFIX . \GaletteEvents\Event::TABLE);
        $update->set(['capacity' => 2])->where([\GaletteEvents\Event::PK => $event]);
        $this->zdb->execute($update);
        $booking = $this->container->make(Booking::class, ['args' => $id]);
        $booking->store();
        $this->assertSame(1, (int)$this->getBookingRow($id)['number_people']);
    }

    /**
     * Set prices per person
     *
     * @param int    $event    Event ID
     * @param ?float $price    Event price
     * @param int    $activity Activity ID
     * @param ?float $extra    Activity price
     */
    private function setPrices(int $event, ?float $price, int $activity, ?float $extra): void
    {
        $update = $this->zdb->update(EVENTS_PREFIX . \GaletteEvents\Event::TABLE);
        $update->set(['price' => $price])->where([\GaletteEvents\Event::PK => $event]);
        $this->zdb->execute($update);
        $update = $this->zdb->update(EVENTS_PREFIX . 'activitiesevents');
        $update->set(['price' => $extra])->where([\GaletteEvents\Activity::PK => $activity]);
        $this->zdb->execute($update);
    }

    /**
     * Amount of members bookings comes from prices, whatever they post
     */
    public function testMemberAmount(): void
    {
        $member_one = $this->getMemberOne();
        $meal = $this->insertActivity('Meal');
        $event = $this->insertEvent('Event');
        $this->linkActivity($event, $meal);
        $this->setPrices(event: $event, price: 20, activity: $meal, extra: 5.5);
        $amount = fn(int $id): float => (float)$this->getBookingRow($id)['payment_amount'];
        $forged = ['event' => (string)$event, 'amount' => '1', 'paid' => '1'];

        $this->logMember($this->dataAdherentOne());
        $this->postBooking(id: null, data: $forged + ['number_people' => '2', 'activities' => [(string)$meal]]);
        $this->expectFlashData(['success_detected' => ['New booking has been successfully added.']]);
        $id = (int)$this->container->make(Bookings::class)->getMemberBookings($member_one->id)[0]->getId();
        $this->assertSame(51.0, $amount($id));
        $this->assertFalse((bool)$this->getBookingRow($id)['is_paid']);

        //prices changes do not apply until the booking itself is changed
        $this->setPrices(event: $event, price: 30, activity: $meal, extra: 5.5);
        $this->postBooking(id: $id, data: $forged + ['number_people' => '2', 'activities' => [(string)$meal], 'comment' => 'Late']);
        $this->assertSame('Late', $this->getBookingRow($id)['comment']);
        $this->assertSame(51.0, $amount($id));
        $this->postBooking(id: $id, data: $forged + ['number_people' => '3']);
        $this->assertSame(90.0, $amount($id));
        $this->flash_data = [];

        $body = (string)$this->app->handle($this->createRequest('events_booking_edit', ['id' => (string)$id]))->getBody();
        $this->assertStringContainsString('Amount to pay:', $body);
        $this->assertStringContainsString('data-amount="90"', $body);
        $this->assertStringNotContainsString('name="amount"', $body);
    }

    /**
     * Those who manage payments get the calculated amount, and can set another one
     */
    public function testProposedAmount(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $meal = $this->insertActivity('Meal');
        $event = $this->insertEvent('Event');
        $this->linkActivity($event, $meal);
        $this->setPrices(event: $event, price: 20, activity: $meal, extra: 5);
        $hidden = $this->insertEvent('Hidden', ['id_group' => $this->createGroup('Group', [$member_two])->getId()]);

        $this->logSuperAdmin();
        $form = $this->createRequest('events_booking_add')->withQueryParams(['event' => (string)$event]);
        $this->assertStringContainsString('id="amount" value="20"', (string)$this->app->handle($form)->getBody());

        $data = ['event' => (string)$event, 'member' => (string)$member_one->id, 'number_people' => '2'];
        $this->postBooking(id: null, data: $data + ['amount' => '']);
        $id = (int)$this->container->make(Bookings::class)->getMemberBookings($member_one->id)[0]->getId();
        $this->assertEquals(40, $this->getBookingRow($id)['payment_amount']);
        $this->postBooking(id: $id, data: ['number_people' => '3'] + $data + ['amount' => '10']);
        $this->assertEquals(10, $this->getBookingRow($id)['payment_amount']);
        //nothing the amount depends on has changed
        $this->postBooking(id: $id, data: ['number_people' => '3'] + $data + ['amount' => '']);
        $this->assertNull($this->getBookingRow($id)['payment_amount']);
        $this->flash_data = [];
        $this->login->logout();

        $get = fn(int $event, array $query) => $this->app->handle(
            $this->createRequest('ajax-events_booking_amount', ['id' => (string)$event])->withQueryParams($query)
        );
        $this->logMember($this->dataAdherentOne());
        $test_response = $get($event, ['people' => '4', 'activities' => [(string)$meal]]);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('data-amount="100"', (string)$test_response->getBody());
        $this->assertSame(404, $get($hidden, [])->getStatusCode());
        $this->assertSame(404, $get($event + $hidden, [])->getStatusCode());
        $other = $this->insertBooking($event, $member_two->id);
        $this->assertSame(404, $get($event, ['booking' => (string)$other])->getStatusCode());
        $this->assertSame(200, $get($event, ['booking' => (string)$id])->getStatusCode());
    }

    /**
     * Members do not owe activities they no longer choose, and keep their amount when nothing they choose has changed
     */
    public function testMemberAmountOfActivities(): void
    {
        $member_one = $this->getMemberOne();
        $meal = $this->insertActivity('Meal');
        $event = $this->insertEvent('Event');
        $this->linkActivity($event, $meal);
        $this->setPrices(event: $event, price: null, activity: $meal, extra: 15);
        $manual = $this->insertEvent('Without prices');
        $amount = fn(int $id): mixed => $this->getBookingRow($id)['payment_amount'];
        $data = ['event' => (string)$event, 'number_people' => '1'];

        $this->logMember($this->dataAdherentOne());
        $this->postBooking(id: null, data: $data + ['activities' => [(string)$meal]]);
        $id = (int)$this->container->make(Bookings::class)->getMemberBookings($member_one->id)[0]->getId();
        $this->assertEquals(15, $amount($id));
        $this->postBooking(id: $id, data: $data);
        $this->assertNull($amount($id));

        //amount entered by staff on an event without prices is kept
        $entered = $this->insertBooking($manual, $member_one->id, ['payment_amount' => 8]);
        $this->postBooking(id: $entered, data: ['event' => (string)$manual, 'number_people' => '2']);
        $this->assertEquals(8, $amount($entered));

        //organizer no longer offers the activity, and changes price
        $this->postBooking(id: $id, data: $data + ['activities' => [(string)$meal]]);
        $this->assertEquals(15, $amount($id));
        $this->setPrices(event: $event, price: 30, activity: $meal, extra: 15);
        $update = $this->zdb->update(EVENTS_PREFIX . 'activitiesevents');
        $update->set(['status' => \GaletteEvents\Activity::NO])->where([\GaletteEvents\Event::PK => $event]);
        $this->zdb->execute($update);
        $this->postBooking(id: $id, data: $data + ['comment' => 'Late']);
        $this->assertSame('Late', $this->getBookingRow($id)['comment']);
        $this->assertEquals(15, $amount($id));
        $this->flash_data = [];
    }

    /**
     * Amount follows the selection when the form is sent before its script has updated it
     */
    public function testProposedAmountLeftAsIs(): void
    {
        $member_one = $this->getMemberOne();
        $event = $this->insertEvent('Event');
        $this->setPrices(event: $event, price: 12.5, activity: $this->insertActivity('Meal'), extra: 5);
        $data = ['event' => (string)$event, 'member' => (string)$member_one->id, 'proposed_amount' => '12.5'];
        $amount = fn(int $id): mixed => $this->getBookingRow($id)['payment_amount'];

        $this->logSuperAdmin();
        $form = $this->createRequest('events_booking_add')->withQueryParams(['event' => (string)$event]);
        $this->assertStringContainsString('name="proposed_amount" value="12.5"', (string)$this->app->handle($form)->getBody());

        //proposed amount is accepted, whatever the currency is
        $this->preferences->pref_currency = 'XPF';
        $this->postBooking(id: null, data: $data + ['number_people' => '1', 'amount' => '12.5']);
        $id = (int)$this->container->make(Bookings::class)->getMemberBookings($member_one->id)[0]->getId();
        $this->assertEquals(12.5, $amount($id));
        $this->preferences->pref_currency = 'EUR';

        $this->postBooking(id: $id, data: $data + ['number_people' => '3', 'amount' => '12.5']);
        $this->assertEquals(37.5, $amount($id));
        //another amount has been entered, or this one has been received
        $this->postBooking(id: $id, data: $data + ['number_people' => '2', 'amount' => '10']);
        $this->assertEquals(10, $amount($id));
        $this->postBooking(id: $id, data: $data + ['number_people' => '4', 'amount' => '12.5', 'paid' => '1']);
        $this->assertEquals(12.5, $amount($id));
        $this->flash_data = [];
    }
}
