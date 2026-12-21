<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Repository\tests\units;

use Galette\Tests\GaletteTestCase;
use GaletteEvents\Filters\EventsList;
use GaletteEvents\tests\EventsFixtures;
use Safe\DateTimeImmutable;

/**
 * Events repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Events extends GaletteTestCase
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
     * Get names of listed events
     *
     * @param bool $bookable Bookable events only
     *
     * @return array<string>
     */
    private function getListed(bool $bookable = false): array
    {
        $events = $this->container->make(\GaletteEvents\Repository\Events::class);
        $names = [];
        foreach ($events->getList($bookable) as $event) {
            $this->assertInstanceOf(\GaletteEvents\Event::class, $event);
            $names[] = (string)$event->getName();
        }
        sort($names);
        return $names;
    }

    /**
     * Get names of events displayed in calendar, from last month to next one
     *
     * @return array<string>
     */
    private function getCalendar(): array
    {
        $filters = new EventsList($this->preferences);
        $filters->calendar_filter = true;
        $filters->start_date_filter = date(__('Y-m-d'), strtotime('-1 month'));
        $filters->end_date_filter = date(__('Y-m-d'), strtotime('+1 month'));
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $names = [];
        foreach ($events->getList(bookable: false, fullcalendar: true) as $event) {
            $this->assertInstanceOf(\ArrayObject::class, $event);
            $names[] = $event['name'];
        }
        sort($names);
        return $names;
    }

    /**
     * Calendar gets all day events with an exclusive end date, other ones with their times
     */
    public function testCalendarTimes(): void
    {
        $day = date('Y-m-d', strtotime('+3 days'));
        $next = date('Y-m-d', strtotime('+4 days'));
        $after = date('Y-m-d', strtotime('+5 days'));
        $this->insertEvent('all day', ['begin_date' => $day, 'end_date' => $next]);
        $this->insertEvent('timed', ['begin_date' => $day, 'end_date' => $day, 'begin_time' => '14:00', 'end_time' => '17:30']);
        $this->insertEvent('begin only', ['begin_date' => $day, 'end_date' => $day, 'begin_time' => '19:00']);
        $this->insertEvent('begin only, two days', ['begin_date' => $day, 'end_date' => $next, 'begin_time' => '19:00']);

        $this->logSuperAdmin();
        $filters = new EventsList($this->preferences);
        $filters->calendar_filter = true;
        $filters->start_date_filter = date(__('Y-m-d'));
        $filters->end_date_filter = date(__('Y-m-d'), strtotime('+1 month'));
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $rows = [];
        $periods = [];
        foreach ($events->getList(bookable: false, fullcalendar: true) as $event) {
            $this->assertInstanceOf(\ArrayObject::class, $event);
            $rows[$event['name']] = [$event['allDay'], $event['start'], $event['end'], $event['begin_date_fmt'], $event['end_date_fmt']];
            $periods[$event['name']] = $event['period'];
        }

        $this->assertSame([true, $day, $after, $day, $next], $rows['all day']);
        $this->assertSame([false, $day . 'T14:00', $day . 'T17:30', $day . ' 14:00', $day . ' 17:30'], $rows['timed']);
        $this->assertSame([false, $day . 'T19:00', null, $day . ' 19:00', $day], $rows['begin only']);
        $this->assertSame([false, $day . 'T19:00', $after . 'T00:00', $day . ' 19:00', $next], $rows['begin only, two days']);
        $this->assertSame($day . ' 14:00 – 17:30', $periods['timed']);
    }

    /**
     * Calendar end date is exclusive: an event beginning that day is not on the requested view
     */
    public function testCalendarExclusiveEnd(): void
    {
        $last = date('Y-m-d', strtotime('+6 days'));
        $end = date('Y-m-d', strtotime('+7 days'));
        $this->insertEvent('last day', ['begin_date' => $last, 'end_date' => $last]);
        $this->insertEvent('end day', ['begin_date' => $end, 'end_date' => $end]);

        $this->logSuperAdmin();
        $filters = new EventsList($this->preferences);
        $filters->calendar_filter = true;
        $filters->start_date_filter = date(__('Y-m-d'));
        $filters->end_date_filter = date(__('Y-m-d'), strtotime($end));
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $names = [];
        foreach ($events->getList(bookable: false, fullcalendar: true) as $event) {
            $this->assertInstanceOf(\ArrayObject::class, $event);
            $names[] = $event['name'];
        }
        $this->assertSame(['last day'], $names);

        //list filter end date is still inclusive
        $filters = new EventsList($this->preferences);
        $filters->start_date_filter = date(__('Y-m-d'));
        $filters->end_date_filter = date(__('Y-m-d'), strtotime($end));
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $names = array_map(fn(\GaletteEvents\Event $event): string => $event->getName(), $events->getList());
        sort($names);
        $this->assertSame(['end day', 'last day'], $names);
    }

    /**
     * Events listed, bookable and displayed in calendar, depending on who is logged in
     */
    public function testVisibility(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $own = $this->createGroup('Own group', [], [$member_one]);
        $other = $this->createGroup('Other group', [], [$member_two]);
        $managed = $this->createGroup('Managed group', [$member_two]);
        $past = [
            'begin_date'    => date('Y-m-d', strtotime('-10 days')),
            'end_date'      => date('Y-m-d', strtotime('-9 days')),
        ];

        $this->insertEvent('public');
        $this->insertEvent('public closed', ['is_open' => false]);
        //bookings are closed, but event is shown in calendar
        $this->insertEvent('public late', ['booking_deadline' => date('Y-m-d', strtotime('-1 day'))]);
        $this->insertBooking($this->insertEvent('public past', $past), $member_one->id);
        $this->insertEvent(
            'public far',
            ['begin_date' => date('Y-m-d', strtotime('+3 months')), 'end_date' => date('Y-m-d', strtotime('+3 months'))]
        );
        $this->insertEvent('own group', ['id_group' => $own->getId()]);
        $this->insertEvent('other group', ['id_group' => $other->getId()]);
        $this->insertEvent('managed', ['id_group' => $managed->getId()]);
        $this->insertEvent('managed past closed', ['id_group' => $managed->getId(), 'is_open' => false] + $past);

        $this->logMember($this->dataAdherentOne());
        $this->assertSame(['own group', 'public', 'public far', 'public past'], $this->getListed());
        $this->assertSame(['own group', 'public', 'public far'], $this->getListed(bookable: true));
        $this->assertSame(['own group', 'public', 'public closed', 'public late', 'public past'], $this->getCalendar());
        $this->login->logout();

        //member two manages a group, and belongs to another one
        $this->logMember($this->dataAdherentTwo());
        $this->assertSame(
            ['managed', 'managed past closed', 'other group', 'public', 'public far'],
            $this->getListed()
        );
        $this->assertSame(['managed', 'other group', 'public', 'public far'], $this->getListed(bookable: true));
        $this->assertSame(
            ['managed', 'managed past closed', 'other group', 'public', 'public closed', 'public late', 'public past'],
            $this->getCalendar()
        );
        $this->login->logout();

        $this->logSuperAdmin();
        $all = [
            'managed', 'managed past closed', 'other group', 'own group',
            'public', 'public closed', 'public far', 'public late', 'public past'
        ];
        $this->assertSame($all, $this->getListed());
        $this->assertSame($all, $this->getListed(bookable: true));
        $this->assertSame(array_values(array_diff($all, ['public far'])), $this->getCalendar());
    }

    /**
     * Events are counted once whatever their bookings, ordered and paginated
     */
    public function testCountOrderAndPages(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $booked = $this->insertEvent('Booked', ['town' => 'Paris']);
        $this->insertBooking($booked, $member_one->id);
        $this->insertBooking($booked, $member_two->id);
        $this->insertEvent('Another', ['town' => 'Rennes']);
        $this->insertEvent('Third', ['town' => 'Arras']);
        $this->logSuperAdmin();

        $filters = new EventsList($this->preferences);
        $filters->show = 2;
        $filters->orderby = \GaletteEvents\Repository\Events::ORDERBY_TOWN;
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $names = array_map(fn(\GaletteEvents\Event $event): string => $event->getName(), $events->getList());
        $this->assertSame(3, $events->getCount());
        //events list is ordered descending by default
        $this->assertSame(['Another', 'Booked'], $names);

        $filters->current_page = 2;
        $names = array_map(fn(\GaletteEvents\Event $event): string => $event->getName(), $events->getList());
        $this->assertSame(['Third'], $names);
        $this->assertSame(3, $events->getCount());
    }

    /**
     * Public events, whatever their state, ended since given date
     */
    public function testGetPublic(): void
    {
        $this->insertEvent('public', ['is_public' => true]);
        $this->insertEvent('public closed', ['is_public' => true, 'is_open' => false]);
        $this->insertEvent(
            'public past',
            ['is_public' => true, 'begin_date' => date('Y-m-d', strtotime('-3 days')), 'end_date' => date('Y-m-d', strtotime('-2 days'))]
        );
        $this->insertEvent('not public');

        $events = $this->container->make(\GaletteEvents\Repository\Events::class);
        $names = fn(string $since): array => array_map(
            fn(\GaletteEvents\Event $event): string => $event->getName(),
            $events->getPublic($since)
        );
        $this->assertEqualsCanonicalizing(['public', 'public closed'], $names(date('Y-m-d')));
        $this->assertEqualsCanonicalizing(['public', 'public closed', 'public past'], $names(date('Y-m-d', strtotime('-1 month'))));
    }

    /**
     * Events are filtered on name, town, group, state and period
     */
    public function testFilters(): void
    {
        $group = $this->createGroup('Group');
        $day = fn(string $shift): string => (new DateTimeImmutable($shift))->format('Y-m-d');
        $past = ['begin_date' => $day('-5 days'), 'end_date' => $day('-4 days')];
        $ongoing = ['begin_date' => $day('-1 day'), 'end_date' => $day('+1 day')];
        $this->insertEvent('Été 100% vélo', ['town' => 'Die']);
        $this->insertEvent('Closed', ['is_open' => false, 'id_group' => $group->getId()]);
        $this->insertEvent('Past', $past);
        $this->insertEvent('Ongoing', $ongoing);

        $this->logSuperAdmin();
        $list = function (array $values): array {
            $filters = new EventsList($this->preferences);
            foreach ($values as $name => $value) {
                $filters->$name = $value;
            }
            $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
            $names = array_map(fn(\GaletteEvents\Event $event): string => $event->getName(), $events->getList());
            $this->assertSame(count($names), $events->getCount());
            sort($names);
            return $names;
        };

        $this->assertSame(['Closed', 'Ongoing', 'Past', 'Été 100% vélo'], $list([]));

        //case does not matter, on name or town
        $this->assertSame(['Été 100% vélo'], $list(['name_filter' => ' VÉLO ']));
        $this->assertSame(['Été 100% vélo'], $list(['name_filter' => 'die']));
        $this->assertSame(['Closed', 'Ongoing', 'Past'], $list(['name_filter' => 'lille']));
        //wildcards and quotes are characters as any others
        $this->assertSame(['Été 100% vélo'], $list(['name_filter' => '%']));
        $this->assertSame([], $list(['name_filter' => '_']));
        $this->assertSame([], $list(['name_filter' => "l'été \\"]));

        $this->assertSame(['Closed'], $list(['group_filter' => $group->getId()]));

        $this->assertSame(
            ['Été 100% vélo'],
            $list(['open_filter' => \GaletteEvents\Repository\Events::FILTER_OPEN])
        );
        $this->assertSame(
            ['Closed', 'Ongoing', 'Past'],
            $list(['open_filter' => \GaletteEvents\Repository\Events::FILTER_CLOSED])
        );
        $this->assertSame(
            ['Closed', 'Ongoing', 'Été 100% vélo'],
            $list(['period_filter' => \GaletteEvents\Repository\Events::FILTER_UPCOMING])
        );
        $this->assertSame(
            ['Past'],
            $list(['period_filter' => \GaletteEvents\Repository\Events::FILTER_PAST])
        );
        $this->assertSame(
            ['Past'],
            $list([
                'name_filter'   => 'lille',
                'open_filter'   => \GaletteEvents\Repository\Events::FILTER_CLOSED,
                'period_filter' => \GaletteEvents\Repository\Events::FILTER_PAST
            ])
        );
    }

    /**
     * Filters do not show members events they cannot see
     */
    public function testFiltersKeepScope(): void
    {
        $this->getMemberOne();
        $group = $this->createGroup('Group');
        $this->insertEvent('Group event', ['id_group' => $group->getId()]);
        $this->insertEvent('Closed event', ['is_open' => false]);
        $this->insertEvent('Public event');

        $this->logMember($this->dataAdherentOne());
        foreach (
            [
                ['name_filter' => 'event'],
                ['open_filter' => \GaletteEvents\Repository\Events::FILTER_OPEN]
            ] as $values
        ) {
            $filters = new EventsList($this->preferences);
            foreach ($values as $name => $value) {
                $filters->$name = $value;
            }
            $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
            $this->assertSame(
                ['Public event'],
                array_map(fn(\GaletteEvents\Event $event): string => $event->getName(), $events->getList())
            );
        }
        $filters = new EventsList($this->preferences);
        $filters->group_filter = $group->getId();
        $events = $this->container->make(\GaletteEvents\Repository\Events::class, ['filters' => $filters]);
        $this->assertSame([], $events->getList());
    }
}
