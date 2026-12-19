<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Repository;

use Analog\Analog;
use ArrayObject;
use Galette\Entity\Adherent;
use GaletteEvents\Booking;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Laminas\Db\Sql\Select;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Entity\Group;
use GaletteEvents\Event;
use GaletteEvents\Filters\EventsList;
use GaletteEvents\Viewer;

/**
 * Events
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Events extends AbstractRepository
{
    protected const string PK = Event::PK;
    protected const string ALIAS = 'e';

    /** @var EventsList */
    protected \Galette\Core\Pagination $filters;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_NAME = 1;
    public const int ORDERBY_TOWN = 2;

    public const int FILTER_DC_OPEN = 0;
    public const int FILTER_OPEN = 1;
    public const int FILTER_CLOSED = 2;

    /** Item of the description shown in calendar: label, and value */
    private const string DESCRIPTION_ITEM = '<li><strong>%1$s</strong> %2$s</li>';

    public const int FILTER_ANY_PERIOD = 0;
    public const int FILTER_UPCOMING = 1;
    public const int FILTER_PAST = 2;

    /**
     * Constructor
     *
     * @param Db            $zdb         Database instance
     * @param Login         $login       Login instance
     * @param History       $history     History instance
     * @param Preferences   $preferences Preferences instance
     * @param ObjectFactory $factory     Object factory
     * @param ?EventsList   $filters     Filtering
     */
    public function __construct(
        Db $zdb,
        Login $login,
        History $history,
        Preferences $preferences,
        ObjectFactory $factory,
        ?EventsList $filters = null
    ) {
        parent::__construct(
            zdb: $zdb,
            login: $login,
            history: $history,
            preferences: $preferences,
            factory: $factory,
            entity: 'Event',
            filters: $filters ?? new EventsList($preferences)
        );
    }

    /**
     * Get events list
     *
     * Members get open and upcoming events that are public or restricted to their groups,
     * and the ones they have booked; group managers also get events of the groups they manage.
     * In calendar, members get all those events, even past or closed ones, in requested dates.
     *
     * @param bool $bookable     get only events current logged-in user can book, not paginated
     * @param bool $fullcalendar get events for fullcalendar display (ie. end date +1 day)
     * @param bool $full         get full list, not paginated
     *
     * @return array<int|string, Event|ArrayObject<string, mixed>>
     */
    public function getList(bool $bookable = false, bool $fullcalendar = false, bool $full = false): array
    {
        try {
            $select = $this->zdb->select(EVENTS_PREFIX . Event::TABLE, 'e');

            $select->join(
                name: ['b' => PREFIX_DB . EVENTS_PREFIX . Booking::TABLE],
                on: 'e.' . Event::PK . '=b.' . Event::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );

            $viewer = Viewer::fromLogin($this->login, $this->zdb);
            if (!$viewer->seesAll()) {
                $managed = $viewer->managed;
                $visible = $this->getVisiblePredicate($viewer);
                $booked = $this->getBookedPredicate($viewer);

                if ($this->filters->calendar_filter) {
                    $set = [$visible, $booked];
                } else {
                    $set = [new PredicateSet(
                        [
                            new Predicate\Operator('e.is_open', '=', 1),
                            new Predicate\Operator('e.begin_date', '>=', date('Y-m-d')),
                            $visible
                        ]
                    )];
                    if (!$bookable) {
                        if (count($managed)) {
                            //managers get events of their groups, whatever their state
                            $set[] = new Predicate\In('e.' . Group::PK, $managed);
                        }
                        $set[] = $booked;
                    } else {
                        $select->where($this->getDeadlinePredicate(date('Y-m-d')));
                    }
                }

                $select->where(new PredicateSet($set, PredicateSet::OP_OR));
            }

            $this->filterDates($select);
            $this->filterSelect($select);

            $select->group(['e.' . Event::PK]);
            $select->order($this->buildOrderClause());

            $this->proceedCount($select);

            if (!$this->filters->calendar_filter && !$bookable && !$full) {
                $this->filters->setLimits($select);
            }
            $results = $this->zdb->execute($select);

            $rows = [];
            foreach ($results as $row) {
                $rows[] = $row;
            }
            $attendees = [];
            if ($this->filters->calendar_filter) {
                $attendees = $this->countAttendees(array_map(fn(ArrayObject $row): int => (int)$row[Event::PK], $rows));
            }

            $events = [];
            foreach ($rows as $row) {
                $event = $this->factory->make(Event::class, ['args' => $row]);
                if (!$this->filters->calendar_filter) {
                    $events[] = $event;
                } else {
                    //required entries for fullcalendar
                    $row['title'] = $row['name'];
                    $row['can_edit'] = $event->canEdit($this->login);
                    foreach ($event->getCalendarBounds($fullcalendar) as $key => $value) {
                        $row[$key] = $value;
                    }
                    if ($fullcalendar === true) {
                        $row['textColor'] = $event->getForegroundColor();
                    }

                    $row['period'] = $event->getPeriod();

                    //extended description
                    $row['begin_date_fmt'] = $this->formatDate($event->getBeginDate(), $event->getBeginTime());
                    $row['end_date_fmt'] = $this->formatDate($event->getEndDate(), $event->getEndTime());
                    $description = $this->describe($event, $row['begin_date_fmt'], $row['end_date_fmt']);

                    $total_attendees = $attendees[$event->getId()]['total'] ?? 0;
                    $paid_attendees = $attendees[$event->getId()]['paid'] ?? 0;

                    $attendees_str = $total_attendees;
                    if ($total_attendees) {
                        //TRANS: %1$s is the number of paid attendees
                        $attendees_str .= ' (' . sprintf(_T('%1$s paid', 'events'), $paid_attendees) . ')';
                    }

                    $description .= sprintf(
                        self::DESCRIPTION_ITEM,
                        _T("Attendees:", "events"),
                        $attendees_str
                    );

                    $description .= '</ul>';

                    $activities = $event->getActivities();
                    if (count($activities)) {
                        $description .= '<h4>' . _T('Activities', 'events') . '</h4>';
                        $description .= '<ul class="ui bulleted list">';
                        foreach ($activities as $activity) {
                            $description .= '<li>' . $this->escape($activity['activity']->getName()) . '</li>';
                        }
                        $description .= '</ul>';
                    }

                    $row['description'] = $description;

                    $events[] = $row;
                }
            }

            return $events;
        } catch (\Exception $e) {
            Analog::log(
                'Cannot list events | ' . $e->getMessage(),
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Apply name, group, state and period filters
     *
     * @param Select $select Select to filter
     */
    private function filterSelect(Select $select): void
    {
        $today = date('Y-m-d');

        if ($this->filters->name_filter !== null) {
            $token = '%' . addcslashes(mb_strtolower($this->filters->name_filter), '%_\\') . '%';
            $select->where(new PredicateSet(
                [
                    new Predicate\Expression('LOWER(e.name) LIKE ?', [$token]),
                    new Predicate\Expression('LOWER(e.town) LIKE ?', [$token])
                ],
                PredicateSet::OP_OR
            ));
        }

        if ($this->filters->group_filter !== null) {
            $select->where(['e.' . Group::PK => $this->filters->group_filter]);
        }

        //same rule as Event::isOpen()
        if ($this->filters->open_filter === self::FILTER_OPEN) {
            $select->where(['e.is_open' => 1]);
            $select->where->greaterThanOrEqualTo('e.begin_date', $today);
            $select->where($this->getDeadlinePredicate($today));
        } elseif ($this->filters->open_filter === self::FILTER_CLOSED) {
            $select->where(new PredicateSet(
                [
                    new Predicate\Operator('e.is_open', '=', 0),
                    new Predicate\Operator('e.begin_date', '<', $today),
                    //no row when there is no deadline
                    new Predicate\Operator('e.booking_deadline', '<', $today)
                ],
                PredicateSet::OP_OR
            ));
        }

        //an event is past once it has ended
        if ($this->filters->period_filter === self::FILTER_UPCOMING) {
            $select->where->greaterThanOrEqualTo('e.end_date', $today);
        } elseif ($this->filters->period_filter === self::FILTER_PAST) {
            $select->where->lessThan('e.end_date', $today);
        }
    }

    /**
     * Apply dates filters
     *
     * @param Select $select Select instance
     */
    private function filterDates(Select $select): void
    {
        if ($this->filters->raw_start_date_filter !== null) {
            if ($this->filters->calendar_filter) {
                //events overlapping requested dates
                $select->where->greaterThanOrEqualTo('e.end_date', $this->filters->raw_start_date_filter);
            } else {
                $select->where->greaterThanOrEqualTo('e.begin_date', $this->filters->raw_start_date_filter);
            }
        }
        if ($this->filters->raw_end_date_filter !== null) {
            if ($this->filters->calendar_filter) {
                //FullCalendar end date is exclusive
                $select->where->lessThan('e.begin_date', $this->filters->raw_end_date_filter);
            } else {
                $select->where->lessThanOrEqualTo('e.begin_date', $this->filters->raw_end_date_filter);
            }
        }
    }

    /**
     * Events without booking deadline, or whose deadline is not over
     *
     * @param string $today Current date, as Y-m-d
     */
    private function getDeadlinePredicate(string $today): PredicateSet
    {
        return new PredicateSet(
            [
                new Predicate\IsNull('e.booking_deadline'),
                new Predicate\Operator('e.booking_deadline', '>=', $today)
            ],
            PredicateSet::OP_OR
        );
    }

    /**
     * Describe an event, as HTML, for the calendar
     *
     * @param Event  $event Event
     * @param string $begin Formatted begin date
     * @param string $end   Formatted end date
     */
    private function describe(Event $event, string $begin, string $end): string
    {
        $description = '<h4>';
        $description .= _T('Event information', 'events');
        $description .= '</h4>';
        $description .= '<ul class="ui bulleted list">';
        $description .= sprintf(self::DESCRIPTION_ITEM, _T("Start date:", "events"), $begin);
        $description .= sprintf(self::DESCRIPTION_ITEM, _T("End date:", "events"), $end);
        if ($event->getLocation() !== '') {
            $description .= sprintf(self::DESCRIPTION_ITEM, _T("Location:", "events"), $this->escape($event->getLocation()));
        }
        if ($comment = $event->getComment()) {
            $description .= sprintf(self::DESCRIPTION_ITEM, _T("Comment:", "events"), $this->escape($comment));
        }
        return $description;
    }

    /**
     * Get events of a calendar subscription
     *
     * Events are the ones of the calendar: public ones, the ones of the
     * viewer groups and the ones they have booked, whatever their state.
     *
     * @param Viewer $viewer Member the subscription belongs to
     * @param string $since  Events ended before this date, as Y-m-d, are left out
     *
     * @return array<Event>
     */
    public function getFeed(Viewer $viewer, string $since): array
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Event::TABLE, 'e');
        $select->join(
            name: ['b' => PREFIX_DB . EVENTS_PREFIX . Booking::TABLE],
            on: 'e.' . Event::PK . '=b.' . Event::PK,
            columns: [],
            type: $select::JOIN_LEFT
        );
        if (!$viewer->seesAll()) {
            $select->where(new PredicateSet(
                [$this->getVisiblePredicate($viewer), $this->getBookedPredicate($viewer)],
                PredicateSet::OP_OR
            ));
        }
        $select->where->greaterThanOrEqualTo('e.end_date', $since);
        $select->group(['e.' . Event::PK]);
        $select->order(['e.begin_date', 'e.' . Event::PK]);

        $events = [];
        foreach ($this->zdb->execute($select) as $row) {
            $events[] = $this->factory->make(Event::class, ['args' => $row]);
        }
        return $events;
    }

    /**
     * Get events published on public pages
     *
     * @param string $since Events ended before this date, as Y-m-d, are left out
     *
     * @return array<Event>
     */
    public function getPublic(string $since): array
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Event::TABLE, 'e');
        $select->where(new Predicate\Operator('e.is_public', '=', 1));
        $select->where->greaterThanOrEqualTo('e.end_date', $since);
        $select->order(['e.begin_date', 'e.' . Event::PK]);

        $events = [];
        foreach ($this->zdb->execute($select) as $row) {
            $events[] = $this->factory->make(Event::class, ['args' => $row]);
        }
        return $events;
    }

    /**
     * Groups whose events a member can see and book: the ones they belong to or manage
     *
     * Events without group are visible to every member.
     *
     * @param Viewer $viewer Member events are listed for
     *
     * @return array<int>
     */
    public static function getVisibleGroups(Viewer $viewer): array
    {
        return array_values(array_unique(array_merge($viewer->groups, $viewer->managed)));
    }

    /**
     * Events visible to a member: public ones, and the ones of their groups
     *
     * @param Viewer $viewer Viewer
     */
    private function getVisiblePredicate(Viewer $viewer): PredicateSet
    {
        $groups = self::getVisibleGroups($viewer);
        $visible = [new Predicate\IsNull('e.' . Group::PK)];
        if (count($groups)) {
            $visible[] = new Predicate\In('e.' . Group::PK, $groups);
        }
        return new PredicateSet($visible, PredicateSet::OP_OR);
    }

    /**
     * Events a member has booked
     *
     * @param Viewer $viewer Viewer
     */
    private function getBookedPredicate(Viewer $viewer): Predicate\PredicateInterface
    {
        return $viewer->id === null
            ? new Predicate\Expression('1 = 0')
            : new Predicate\Operator('b.' . Adherent::PK, '=', $viewer->id);
    }

    /**
     * Is an event of this group visible to a member
     *
     * @param ?int   $group  Event group, if any
     * @param Viewer $viewer Member events are listed for
     */
    public static function isVisible(?int $group, Viewer $viewer): bool
    {
        return $viewer->seesAll()
            || $group === null
            || in_array($group, self::getVisibleGroups($viewer), strict: true);
    }

    /**
     * Count attendees of events, and the paid ones
     *
     * @param array<int> $ids Events identifiers
     *
     * @return array<int, array{total: int, paid: int}>
     */
    private function countAttendees(array $ids): array
    {
        if (count($ids) === 0) {
            return [];
        }

        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE, 'b');
        $select->columns([
            Event::PK,
            'is_paid',
            'count' => new Expression('SUM(b.number_people)')
        ]);
        $select->where([Event::PK => $ids]);
        $select->group([Event::PK, 'is_paid']);

        $attendees = [];
        foreach ($this->zdb->execute($select) as $row) {
            $id = (int)$row[Event::PK];
            $attendees[$id] ??= ['total' => 0, 'paid' => 0];
            $attendees[$id]['total'] += (int)$row['count'];
            if ($row['is_paid']) {
                $attendees[$id]['paid'] += (int)$row['count'];
            }
        }
        return $attendees;
    }

    /**
     * Format a date for the calendar
     *
     * @param string $date Date, as Y-m-d
     */
    private function formatDate(string $date, ?string $time = null): string
    {
        $formatted = (new \DateTime($date))->format(__('Y-m-d'));
        return $time === null ? $formatted : $formatted . ' ' . $time;
    }

    /**
     * Escape a value typed by users for the calendar HTML description
     *
     * @param string $value Value to escape
     */
    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    private function buildOrderClause(): array
    {
        $column = match ($this->filters->orderby) {
            self::ORDERBY_NAME => 'e.name',
            self::ORDERBY_TOWN => 'e.town',
            default => 'e.begin_date',
        };
        return [$column . ' ' . $this->filters->getDirection()];
    }
}
