<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\tests\units;

use Galette\Tests\GaletteTestCase;
use GaletteEvents\Activity;
use GaletteEvents\tests\EventsFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\strtotime;

/**
 * Event entity tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Event extends GaletteTestCase
{
    use EventsFixtures;

    protected int $seed = 20260926151512;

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
            'save'          => '1',
        ];
    }

    /**
     * New events are fully initialized
     */
    public function testEmpty(): void
    {
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertNull($event->getId());
        $this->assertSame('', $event->getName());
        $this->assertSame('', $event->getCreationDate());
        $this->assertSame(date('Y-m-d'), $event->getBeginDate());
        $this->assertSame(date('Y-m-d'), $event->getEndDate());
        $this->assertNull($event->getGroup());
        $this->assertSame([], $event->getActivities());
        $this->assertSame([], $event->getErrors());
    }

    /**
     * Group managers create events of the groups they manage
     */
    public function testManagerCreatesEvent(): void
    {
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two]);
        $other = $this->createGroup('Other group', [], [$member_two]);
        $this->logMember($this->dataAdherentTwo());

        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertFalse($event->check($this->getFormValues(['group' => (string)$other->getId()])));
        $this->assertSame([_T('Please select a group you own!', 'events')], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');

        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($this->getFormValues(['group' => (string)$managed->getId()])));
        $event->store();

        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame($managed->getId(), $event->getGroup());
    }

    /**
     * Events are stored with mandatory values only
     */
    public function testStoreMandatoryValuesOnly(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check([
            'name'          => 'Event',
            'town'          => 'Lille',
            'begin_date'    => date('Y-m-d', strtotime('+10 days')),
        ]));
        $event->store();

        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame('Event', $event->getName());
        $this->assertSame('', $event->getAddress());
        $this->assertNull($event->getGroup());
    }

    /**
     * Optional values may be NULL in database
     */
    public function testLoadNullValues(): void
    {
        $id = $this->insertEvent('Event', ['comment' => null, 'country' => null]);

        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $id]);
        $this->assertSame('', $event->getComment());
        $this->assertNull($event->getGroup());
        $this->assertSame('', $event->getColor());
    }

    /**
     * Text over the color of an event is always readable
     */
    #[DataProvider('foregroundColors')]
    public function testForegroundColor(?string $color, string $expected): void
    {
        $id = $this->insertEvent('Event', ['color' => $color]);

        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $id]);
        $this->assertSame($expected, $event->getForegroundColor());
    }

    /**
     * Colors of events, and the one of their text
     *
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function foregroundColors(): array
    {
        return [
            'no color'      => [null, ''],
            'empty color'   => ['', ''],
            'black'         => ['#000000', 'white'],
            'white'         => ['#ffffff', 'black'],
            'dark blue'     => ['#1565c0', 'white'],
            'light yellow'  => ['#fff59d', 'black'],
            'medium red'    => ['#e53935', 'black'],
            'medium grey'   => ['#7f7f7f', 'black'],
        ];
    }

    /**
     * Activities linked to an event are added, changed and removed
     */
    public function testActivitiesSync(): void
    {
        $this->logSuperAdmin();
        $dinner = $this->insertActivity('Dinner');
        $lodging = $this->insertActivity('Lodging');
        $visit = $this->insertActivity('Visit');
        $ids = array_map(strval(...), [$dinner, $lodging, $visit]);

        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($this->getFormValues([
            'activities_ids'    => $ids,
            'activities_status' => ['1', '1', '2'],
        ])));
        $event->store();
        $id = (int)$event->getId();
        $this->assertSame([$dinner => 1, $lodging => 1, $visit => 2], $this->getEventActivities($id));

        //change status of activities that are not the last one
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $id]);
        $this->assertTrue($event->check($this->getFormValues([
            'activities_ids'    => $ids,
            'activities_status' => ['2', '0', '2'],
        ])));
        $event->store();
        $this->assertSame([$dinner => 2, $lodging => 0, $visit => 2], $this->getEventActivities($id));

        //remove two activities before storing
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $id]);
        $this->assertTrue($event->check($this->getFormValues([
            'remove_activity'   => '1',
            'detach_activity'   => (string)$dinner,
            'activities_ids'    => $ids,
            'activities_status' => ['2', '0', '2'],
        ])));
        $this->assertTrue($event->check($this->getFormValues([
            'remove_activity'   => '1',
            'detach_activity'   => (string)$lodging,
            'activities_ids'    => [(string)$lodging, (string)$visit],
            'activities_status' => ['0', '2'],
        ])));
        $event->store();
        $this->assertSame([$visit => 2], $this->getEventActivities($id));

        //reloading does not keep activities of the previous event
        $other = (int)$this->insertEvent('Other event');
        $event->load($other);
        $this->assertSame([], $event->getActivities());
    }

    /**
     * Only active activities can be attached to events
     */
    public function testInactiveActivities(): void
    {
        $this->logSuperAdmin();
        $dinner = $this->insertActivity('Dinner');
        $lodging = $this->insertActivity('Lodging');
        $update = $this->zdb->update(EVENTS_PREFIX . \GaletteEvents\Activity::TABLE);
        $update->set(['is_active' => $this->zdb->isPostgres() ? 'false' : 0])
            ->where([\GaletteEvents\Activity::PK => $lodging]);
        $this->zdb->execute($update);

        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertSame(
            [$dinner],
            array_map(fn($row): int => (int)$row[\GaletteEvents\Activity::PK], $event->availableActivities())
        );

        $this->assertTrue($event->check($this->getFormValues([
            'add_activity'      => '1',
            'attach_activity'   => (string)$lodging,
        ])));
        $this->assertSame([], $event->getActivities());
    }

    /**
     * Edition rights are checked for given login, not for the one the event has been loaded with
     */
    public function testCanEditChecksGivenLogin(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $managed = $this->createGroup('Managed group', [$member_two]);
        $other = $this->createGroup('Other group', [$member_one]);
        $managed_event = $this->insertEvent('Managed event', ['id_group' => $managed->getId()]);
        $other_event = $this->insertEvent('Other event', ['id_group' => $other->getId()]);

        //events are loaded with member one logged in
        $this->logMember($this->dataAdherentOne());
        $manager = new \Galette\Core\Login($this->zdb, $this->i18n);
        $this->assertTrue($manager->login($this->dataAdherentTwo()['login_adh'], $this->dataAdherentTwo()['mdp_adh']));

        $this->assertTrue($this->container->make(\GaletteEvents\Event::class, ['args' => $managed_event])->canEdit($manager));
        $this->assertFalse($this->container->make(\GaletteEvents\Event::class, ['args' => $other_event])->canEdit($manager));
        $this->assertFalse($this->container->make(\GaletteEvents\Event::class, ['args' => $this->insertEvent('Public event')])->canEdit($manager));
    }

    /**
     * Posted values are checked
     */
    public function testCheck(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);

        $this->assertFalse($event->check(['begin_date' => '']));
        $this->assertSame(['Begin date is mandatory', 'Name is mandatory'], $event->getErrors());
        $this->assertFalse($event->check($this->getFormValues(['begin_date' => 'tomorrow'])));
        $this->assertSame(['- Wrong date format (Y-m-d) for Begin date!'], $event->getErrors());
        $this->assertFalse($event->check($this->getFormValues(['begin_date' => '2026-10-10', 'end_date' => '2026-10-09'])));
        $this->assertSame(['End date must be later or equal to begin date'], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');

        //end date defaults to begin date
        $values = $this->getFormValues(['begin_date' => '2026-10-10']);
        unset($values['end_date']);
        $this->assertTrue($event->check($values));
        $this->assertSame('2026-10-10', $event->getEndDate());
        $this->assertTrue($event->isOpenFlag());

        $this->assertTrue($event->check($this->getFormValues(['open' => null])));
        $values = $this->getFormValues();
        unset($values['open']);
        $this->assertTrue($event->check($values));
        $this->assertFalse($event->isOpenFlag());
        $this->assertFalse($event->isOpen());
    }

    /**
     * Times are optional, events without begin time last all day
     */
    public function testTimes(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->isAllDay());

        $this->assertTrue($event->check($this->getFormValues(['begin_time' => '14:00', 'end_time' => '17:30:00'])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame('14:00', $event->getBeginTime());
        $this->assertSame('17:30', $event->getEndTime());
        $this->assertFalse($event->isAllDay());

        //begin time only
        $this->assertTrue($event->check($this->getFormValues(['begin_time' => '19:00', 'end_time' => ''])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame('19:00', $event->getBeginTime());
        $this->assertNull($event->getEndTime());

        //back to all day
        $this->assertTrue($event->check($this->getFormValues(['begin_time' => '', 'end_time' => ''])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertNull($event->getBeginTime());
        $this->assertTrue($event->isAllDay());

        //end before begin is fine on another day
        $this->assertTrue($event->check($this->getFormValues(['begin_time' => '20:00', 'end_time' => '02:00'])));

        $same_day = ['begin_date' => '2026-10-10', 'end_date' => '2026-10-10'];
        $this->assertFalse($event->check($this->getFormValues(['begin_time' => '20:00', 'end_time' => '19:59'] + $same_day)));
        $this->assertSame(['End time must be later or equal to begin time'], $event->getErrors());
        $this->assertTrue($event->check($this->getFormValues(['begin_time' => '20:00', 'end_time' => '20:00'] + $same_day)));

        $this->assertFalse($event->check($this->getFormValues(['begin_time' => '', 'end_time' => '20:00'])));
        $this->assertSame(['End time requires a begin time'], $event->getErrors());

        $this->assertFalse($event->check($this->getFormValues(['begin_time' => '25:00', 'end_time' => ''])));
        $this->assertSame(['- Wrong time format (HH:MM) for Begin time!'], $event->getErrors());
        //all day switch drops typed times, even wrong ones
        $this->assertTrue($event->check($this->getFormValues(['all_day' => '1', 'begin_time' => '25:00', 'end_time' => '20:00'])));
        $this->assertNull($event->getBeginTime());
        $this->assertNull($event->getEndTime());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
    }

    /**
     * Period displays what both ends share once
     */
    public function testPeriod(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $one_day = ['begin_date' => '2026-11-05', 'end_date' => '2026-11-05'];
        $two_days = ['begin_date' => '2026-11-05', 'end_date' => '2026-11-06'];
        $cases = [
            ['2026-11-05', $one_day + ['begin_time' => '', 'end_time' => '']],
            ['2026-11-05 – 2026-11-06', $two_days + ['begin_time' => '', 'end_time' => '']],
            ['2026-11-05 18:30 – 20:00', $one_day + ['begin_time' => '18:30', 'end_time' => '20:00']],
            ['2026-11-05 18:30', $one_day + ['begin_time' => '18:30', 'end_time' => '18:30']],
            ['2026-11-05 19:00', $one_day + ['begin_time' => '19:00', 'end_time' => '']],
            ['2026-11-05 19:00 – 2026-11-06', $two_days + ['begin_time' => '19:00', 'end_time' => '']],
            ['2026-11-05 19:00 – 2026-11-06 02:00', $two_days + ['begin_time' => '19:00', 'end_time' => '02:00']],
        ];
        foreach ($cases as [$expected, $values]) {
            $this->assertTrue($event->check($this->getFormValues($values)));
            $this->assertSame($expected, $event->getPeriod());
        }
    }

    /**
     * Events are removed with their bookings and activities links
     */
    public function testRemove(): void
    {
        $member_one = $this->getMemberOne();
        $id = $this->insertEvent('Event');
        $this->linkActivity($id, $this->insertActivity('Dinner'));
        $this->insertBooking($id, $member_one->id, ['number_people' => 3, 'is_paid' => $this->zdb->isPostgres() ? 'true' : 1]);

        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $id]);
        $event->remove();
        $this->assertSame(0, $this->countBookings($id));
        $this->assertSame([], $this->getEventActivities($id));
        $this->expectException(\GaletteEvents\NotFoundException::class);
        $this->container->make(\GaletteEvents\Event::class)->load($id);
    }

    /**
     * Closed events are stored closed, and reopened
     */
    public function testStoreOpenFlag(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($this->getFormValues(['open' => null])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertFalse($event->isOpenFlag());

        $this->assertTrue($event->check($this->getFormValues()));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertTrue($event->isOpenFlag());
    }

    /**
     * Events are stored in the running transaction, and nothing is kept when storage fails
     */
    public function testStoreTransactions(): void
    {
        $this->logSuperAdmin();
        //leave the test transaction: storage opens its own one, as it does outside of tests
        $this->zdb->connection->rollBack();

        //an unknown group breaks the foreign key
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($this->getFormValues(['group' => '999999'])));
        try {
            $event->store();
            $this->fail('An event of an unknown group must not be stored');
        } catch (\PDOException) {
            //expected
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error');
        $this->assertNull($event->getId());
        $this->assertFalse($this->zdb->connection->inTransaction());
        $this->assertSame(0, $this->zdb->execute($this->zdb->select(EVENTS_PREFIX . \GaletteEvents\Event::TABLE))->count());

        //the transaction opened by the caller is left to it
        $this->zdb->connection->beginTransaction();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($this->getFormValues()));
        $event->store();
        $this->assertTrue($this->zdb->connection->inTransaction());
        $this->zdb->connection->rollBack();
        $this->assertSame(0, $this->zdb->execute($this->zdb->select(EVENTS_PREFIX . \GaletteEvents\Event::TABLE))->count());
    }

    /**
     * Only events without group can be public
     */
    public function testPublic(): void
    {
        $this->logSuperAdmin();
        $group = $this->createGroup('Group');
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertFalse($event->isPublic());

        $this->assertTrue($event->check($this->getFormValues(['public' => '1'])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertTrue($event->isPublic());

        $values = $this->getFormValues();
        $this->assertTrue($event->check($values));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertFalse($event->isPublic());

        $this->assertFalse($event->check($this->getFormValues(['public' => '1', 'group' => (string)$group->getId()])));
        $this->assertSame(['An event restricted to a group cannot be public'], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
    }

    /**
     * Staff members choose who can see an event in one place
     */
    public function testVisibility(): void
    {
        $this->logSuperAdmin();
        $group = $this->createGroup('Group');
        $event = $this->container->make(\GaletteEvents\Event::class);

        //a group chosen before switching to another choice is ignored
        $group_id = (string)$group->getId();
        $this->assertTrue($event->check($this->getFormValues(['visibility' => 'public', 'group' => $group_id])));
        $this->assertTrue($event->isPublic());
        $this->assertNull($event->getGroup());

        $this->assertTrue($event->check($this->getFormValues(['visibility' => 'group', 'group' => $group_id, 'public' => '1'])));
        $this->assertFalse($event->isPublic());
        $this->assertSame($group->getId(), $event->getGroup());

        $this->assertTrue($event->check($this->getFormValues(['visibility' => 'members', 'group' => $group_id, 'public' => '1'])));
        $this->assertFalse($event->isPublic());
        $this->assertNull($event->getGroup());

        //a group must be chosen, the event would be shown to every member otherwise
        $this->assertFalse($event->check($this->getFormValues(['visibility' => 'group', 'group' => '0'])));
        $this->assertSame(['Please choose the group that can see the event'], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
    }

    /**
     * Summary presents the event, or else the beginning of its comment
     */
    public function testSummary(): void
    {
        $this->logSuperAdmin();
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertSame('', $event->getSummary());
        $this->assertSame('', $event->getShortDescription());

        $comment = "Departure from the office at 7:30.\n\nFirst day: eighteen kilometres along the river, "
            . 'second day: fifteen kilometres back through the woods, with a stop at the lookout for lunch.';
        $this->assertTrue($event->check($this->getFormValues(['summary' => ' Two days of walking ', 'comment' => $comment])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame('Two days of walking', $event->getSummary());
        $this->assertSame('Two days of walking', $event->getShortDescription());

        //no summary: comment is cut between two words
        $this->assertTrue($event->check($this->getFormValues(['summary' => '', 'comment' => $comment])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => (int)$event->getId()]);
        $this->assertSame('', $event->getSummary());
        $this->assertSame(
            'Departure from the office at 7:30. First day: eighteen kilometres along the river, '
            . 'second day: fifteen kilometres back through the woods, with a stop at the…',
            $event->getShortDescription()
        );

        $this->assertTrue($event->check($this->getFormValues(['comment' => 'Short comment'])));
        $this->assertSame('Short comment', $event->getShortDescription());

        $this->assertFalse($event->check($this->getFormValues(['summary' => str_repeat('é', 256)])));
        $this->assertSame(['Summary cannot be longer than 255 characters'], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
    }

    /**
     * Number of attendees and booking date may be limited
     */
    public function testLimits(): void
    {
        $this->logSuperAdmin();
        $make = fn(): \GaletteEvents\Event => $this->container->make(\GaletteEvents\Event::class);
        $begin = date('Y-m-d', strtotime('+10 days'));
        $values = ['begin_date' => $begin, 'end_date' => $begin, 'open' => '1'];

        $event = $make();
        foreach (['0', '-1', '1.5', 'many', '99999999999'] as $capacity) {
            $this->assertFalse($event->check($this->getFormValues($values + ['capacity' => $capacity])), $capacity);
            $this->assertSame(['Maximum number of attendees must be a positive number'], $event->getErrors());
        }
        $this->assertFalse($event->check($this->getFormValues($values + ['booking_deadline' => date('Y-m-d', strtotime('+11 days'))])));
        $this->assertSame(['Booking deadline must be earlier or equal to begin date'], $event->getErrors());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');

        $today = date('Y-m-d');
        $event = $make();
        $this->assertTrue($event->check($this->getFormValues($values + ['capacity' => '12', 'booking_deadline' => $today])));
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $event->getId()]);
        $this->assertSame(12, $event->getCapacity());
        $this->assertSame(12, $event->getPlacesLeft());
        $this->assertSame($today, $event->getBookingDeadline());
        $this->assertTrue($event->isOpen());

        //a mistyped deadline does not remove the current one
        $this->assertFalse($event->check($this->getFormValues($values + ['booking_deadline' => '1st of March'])));
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
        $this->assertSame($today, $event->getBookingDeadline());

        $this->assertTrue($event->check($this->getFormValues($values + ['capacity' => '', 'booking_deadline' => date('Y-m-d', strtotime('-1 day'))])));
        $this->assertFalse($event->isOpen());
        $event->store();
        $event = $this->container->make(\GaletteEvents\Event::class, ['args' => $event->getId()]);
        $this->assertNull($event->getCapacity());
        $this->assertNull($event->getPlacesLeft());
        $this->assertFalse($event->isFull());
        $this->assertNull($event->duplicate()->getBookingDeadline());
    }

    /**
     * Amounts are calculated from prices per person, of the event and of its activities
     */
    public function testPrices(): void
    {
        $this->logSuperAdmin();
        $meal = $this->insertActivity('Meal');
        $visit = $this->insertActivity('Visit');
        $bus = $this->insertActivity('Bus');
        $values = $this->getFormValues([
            'price'             => '12,5',
            'activities_ids'    => [(string)$meal, (string)$visit, (string)$bus],
            'activities_status' => [(string)Activity::YES, (string)Activity::YES, (string)Activity::NO],
            'activities_prices' => ['7.2', '', '100']
        ]);
        $event = $this->container->make(\GaletteEvents\Event::class);
        $this->assertTrue($event->check($values), implode(', ', $event->getErrors()));
        $event->store();

        $load = fn(): \GaletteEvents\Event => $this->container->make(\GaletteEvents\Event::class, ['args' => $event->getId()]);
        $event = $load();
        $this->assertSame(12.5, $event->getPrice());
        $this->assertSame([$meal => 7.2, $visit => null, $bus => 100.0], array_map(fn(array $entry): ?float => $entry['price'], $event->getActivities()));
        $this->assertSame(12.5, $event->getAmount(1, []));
        $this->assertSame(59.1, $event->getAmount(3, [$meal, $visit]));
        //activity is not offered
        $this->assertSame(25.0, $event->getAmount(2, [$bus]));

        //activities form does not post any price: they are kept
        unset($values['activities_prices'], $values['price']);
        $this->assertTrue($event->check($values));
        $event->store();
        $this->assertSame(19.7, $load()->getAmount(1, [$meal]));
        $this->assertSame(19.7, $load()->duplicate()->getAmount(1, [$meal]));

        //no price is not the same as free
        $this->assertTrue($event->check($values + ['price' => '', 'activities_prices' => ['0', '', '']]));
        $event->store();
        $this->assertNull($load()->getPrice());
        $this->assertNull($load()->getAmount(2, [$visit]));
        $this->assertSame(0.0, $load()->getAmount(2, [$meal]));

        foreach (['-1', 'ten'] as $price) {
            $this->assertFalse($event->check($values + ['price' => $price]));
            $this->assertSame(['Prices must be positive numbers'], $event->getErrors());
        }
        $this->assertFalse($event->check($values + ['activities_prices' => ['1.234', '', '']]));
        $this->assertSame(['Amount cannot have more than 2 decimals'], $event->getErrors());
        //refused price is refused again
        for ($i = 0; $i < 2; ++$i) {
            $this->assertFalse($event->check($values + ['price' => '9.999']));
            $this->assertSame(['Amount cannot have more than 2 decimals'], $event->getErrors());
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store an event');
    }
}
