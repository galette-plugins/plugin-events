<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Repository;

use Analog\Analog;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Galette\Access\AccessControl;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use GaletteEvents\Event;
use GaletteEvents\Booking;
use GaletteEvents\Filters\BookingsList;
use Laminas\Db\Sql\Select;

use function Safe\strtotime;

/**
 * Bookings
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Bookings extends AbstractRepository
{
    protected const string PK = Booking::PK;
    protected const string ALIAS = 'b';

    /** @var BookingsList */
    protected \Galette\Core\Pagination $filters;

    private float $sum = 0;
    private int $people = 0;

    public const int ORDERBY_EVENT = 0;
    public const int ORDERBY_MEMBER = 1;
    public const int ORDERBY_BOOKDATE = 2;
    public const int ORDERBY_PAID = 3;

    public const int FILTER_DC_PAID = 0;
    public const int FILTER_PAID = 1;
    public const int FILTER_NOT_PAID = 2;
    public const int FILTER_NO_AMOUNT = 3;

    /**
     * Constructor
     *
     * @param Db            $zdb           Database instance
     * @param Login         $login         Login instance
     * @param History       $history       History instance
     * @param Preferences   $preferences   Preferences instance
     * @param ObjectFactory $factory       Object factory
     * @param AccessControl $accessControl Access control, to restrict the list
     * @param ?BookingsList $filters       Filtering
     */
    public function __construct(
        Db $zdb,
        Login $login,
        History $history,
        Preferences $preferences,
        ObjectFactory $factory,
        private readonly AccessControl $accessControl,
        ?BookingsList $filters = null
    ) {
        parent::__construct(
            zdb: $zdb,
            login: $login,
            history: $history,
            preferences: $preferences,
            factory: $factory,
            entity: 'Booking',
            filters: $filters ?? new BookingsList($preferences)
        );
    }

    /**
     * Get booking list
     *
     * @param bool $full Export full list (no pagination), defaults to false
     *
     * @return array<Booking>
     */
    public function getList(bool $full = false): array
    {
        try {
            $select = $this->buildSelect();
            $this->calculateTotals($select);
            $this->proceedCount($select);
            $select->order($this->buildOrderClause());

            if ($full !== true) {
                $this->filters->setLimits($select);
            }
            $results = $this->zdb->execute($select);

            $bookings = [];
            foreach ($results as $row) {
                $booking = $this->factory->make(Booking::class, ['args' => $row]);
                $bookings[] = $booking;
            }
            $this->loadEvents($bookings);

            return $bookings;
        } catch (\Exception $e) {
            Analog::log(
                'Cannot list bookings | ' . $e->getMessage(),
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Get the booking of a member on an event, if any
     *
     * @param Event $event  Event
     * @param int   $member Member ID
     */
    public function getMemberBooking(Event $event, int $member): ?Booking
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->where([Event::PK => $event->getId(), Adherent::PK => $member]);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : $this->factory->make(Booking::class, ['args' => $row])->useEvent($event);
    }

    /**
     * Get the bookings of a member, last events first
     *
     * @param int  $member Member ID
     * @param ?int $limit  Number of bookings, all of them when null
     * @param int  $offset Number of bookings to skip
     *
     * @return array<Booking>
     */
    public function getMemberBookings(int $member, ?int $limit = null, int $offset = 0): array
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE, 'b');
        $select->join(
            ['e' => PREFIX_DB . EVENTS_PREFIX . Event::TABLE],
            'b.' . Event::PK . '= e.' . Event::PK,
            []
        );
        $select->where(['b.' . Adherent::PK => $member]);
        $select->order(['e.begin_date DESC', 'b.' . Booking::PK . ' DESC']);
        if ($limit !== null) {
            $select->limit($limit)->offset($offset);
        }

        $bookings = [];
        foreach ($this->zdb->execute($select) as $row) {
            $bookings[] = $this->factory->make(Booking::class, ['args' => $row]);
        }
        $this->loadEvents($bookings);
        return $bookings;
    }

    /**
     * Count the bookings of a member
     *
     * @param int $member Member ID
     */
    public function countMemberBookings(int $member): int
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->columns(['count' => new Expression('COUNT(' . Booking::PK . ')')]);
        $select->where([Adherent::PK => $member]);
        return (int)$this->zdb->execute($select)->current()['count'];
    }

    /**
     * Get what a member booked on events, without loading bookings nor their activities
     *
     * @param int        $member Member ID
     * @param array<int> $events Events identifiers
     *
     * @return array<int, array{id: int, date: string, number_people: int, paid: bool, amount: ?float}> By event
     */
    public function getMemberSelections(int $member, array $events): array
    {
        if ($events === []) {
            return [];
        }

        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->where([Adherent::PK => $member, Event::PK => $events]);
        $select->order([Booking::PK]);

        $selections = [];
        foreach ($this->zdb->execute($select) as $row) {
            //as getMemberBooking(): the first one, would a member have several on an event
            $selections[(int)$row[Event::PK]] ??= [
                'id' => (int)$row[Booking::PK],
                'date' => (string)$row['booking_date'],
                'number_people' => (int)($row['number_people'] ?? 1),
                'paid' => (bool)$row['is_paid'],
                'amount' => $row['payment_amount'] === null ? null : (float)$row['payment_amount']
            ];
        }
        return $selections;
    }

    /**
     * Get every booking of an event
     *
     * @param Event $event Event
     *
     * @return list<Booking>
     */
    public function getEventBookings(Event $event): array
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->where([Event::PK => $event->getId()]);
        $bookings = [];
        foreach ($this->zdb->execute($select) as $row) {
            $bookings[] = $this->factory->make(Booking::class, ['args' => $row])->useEvent($event);
        }
        return $bookings;
    }

    /**
     * Get bookings whose member has to be reminded of the event
     *
     * Events begin within given days; those who booked today already know.
     *
     * @param int $days Number of days before events, 0 for no reminder
     *
     * @return list<Booking>
     */
    public function getToRemind(int $days): array
    {
        if ($days <= 0) {
            return [];
        }

        $today = date('Y-m-d');
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE, 'b');
        $select->join(
            ['e' => PREFIX_DB . EVENTS_PREFIX . Event::TABLE],
            'b.' . Event::PK . '= e.' . Event::PK,
            []
        );
        $select->where->isNull('b.reminder_date')
            ->greaterThan('e.begin_date', $today)
            ->lessThanOrEqualTo('e.begin_date', date('Y-m-d', strtotime('+' . $days . ' days')))
            ->lessThan('b.creation_date', $today);
        $select->order(['e.begin_date', 'b.' . Booking::PK]);

        $bookings = [];
        foreach ($this->zdb->execute($select) as $row) {
            $bookings[] = $this->factory->make(Booking::class, ['args' => $row]);
        }
        $this->loadEvents($bookings);
        return $bookings;
    }

    /**
     * Get figures of filtered bookings
     *
     * @return array{bookings: int, people: int, paid: int, amount: float, received: float}
     */
    public function getSummary(): array
    {
        $select = $this->buildSelect();
        $select->columns([
            'bookings'  => new Expression('COUNT(*)'),
            'people'    => new Expression('SUM(COALESCE(b.number_people, 1))'),
            'paid'      => new Expression('SUM(CASE WHEN b.is_paid = true THEN 1 ELSE 0 END)'),
            'amount'    => new Expression('SUM(b.payment_amount)'),
            'received'  => new Expression('SUM(CASE WHEN b.is_paid = true THEN b.payment_amount ELSE 0 END)')
        ]);
        $row = $this->zdb->execute($select)->current();
        return [
            'bookings'  => (int)$row['bookings'],
            'people'    => (int)$row['people'],
            'paid'      => (int)$row['paid'],
            'amount'    => (float)$row['amount'],
            'received'  => (float)$row['received']
        ];
    }

    /**
     * Mark bookings as paid: all of them, or none if one fails
     *
     * Bookings that have been paid, changed or removed since they have been loaded are skipped.
     *
     * @param array<Booking> $bookings       Payable bookings
     * @param int            $payment_method Payment type ID
     *
     * @return array<Booking> Bookings that have been marked as paid
     */
    public function markPaid(array $bookings, int $payment_method): array
    {
        $paid = [];
        $this->zdb->beginTransaction();
        try {
            foreach ($bookings as $booking) {
                if ($booking->markPaid($payment_method)->storePayment()) {
                    $paid[] = $booking;
                }
            }
            $this->zdb->commit();
        } catch (\Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }
        return $paid;
    }

    /**
     * Load events of listed bookings, once each
     *
     * @param array<Booking> $bookings Bookings
     */
    private function loadEvents(array $bookings): void
    {
        $ids = array_unique(array_map(fn(Booking $booking): int => (int)$booking->getEventId(), $bookings));
        if (count($ids) === 0) {
            return;
        }

        $select = $this->zdb->select(EVENTS_PREFIX . Event::TABLE);
        $select->where([Event::PK => array_values($ids)]);
        $events = [];
        foreach ($this->zdb->execute($select) as $row) {
            $events[(int)$row[Event::PK]] = $this->factory->make(Event::class, ['args' => $row]);
        }

        foreach ($bookings as $booking) {
            $booking->useEvent($events[$booking->getEventId()]);
        }
    }

    /**
     * Builds the SELECT statement, filtered but neither ordered nor limited
     */
    private function buildSelect(): Select
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE, 'b');

        //joined tables are used for filtering and ordering only, their columns would override bookings ones
        $select->join(
            ['a' => PREFIX_DB . Adherent::TABLE],
            'b.' . Adherent::PK . '= a.' . Adherent::PK,
            []
        );
        $select->join(
            ['e' => PREFIX_DB . EVENTS_PREFIX . Event::TABLE],
            'b.' . Event::PK . '= e.' . Event::PK,
            []
        );

        $this->buildWhereClause($select);
        return $select;
    }

    /**
     * Calculate amounts and attendees totals of all selected bookings
     *
     * @param Select $select Original select
     */
    private function calculateTotals(Select $select): void
    {
        $sum_select = clone $select;
        $sum_select->columns([
            'sum'       => new Expression('SUM(b.payment_amount)'),
            'people'    => new Expression('SUM(COALESCE(b.number_people, 1))')
        ]);
        $totals = $this->zdb->execute($sum_select)->current();
        $this->sum = round((float)$totals['sum'], 2);
        $this->people = (int)$totals['people'];
    }

    /**
     * Builds where clause, for filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildWhereClause(Select $select): void
    {
        try {
            switch ($this->filters->paid_filter) {
                case self::FILTER_PAID:
                    $select->where(['b.is_paid' => 1]);
                    break;
                case self::FILTER_NOT_PAID:
                    $select->where(['b.is_paid' => 0]);
                    break;
                case self::FILTER_NO_AMOUNT:
                    $select->where(new PredicateSet(
                        [
                            new Predicate\IsNull('b.payment_amount'),
                            new Predicate\Operator('b.payment_amount', '=', 0)
                        ],
                        PredicateSet::OP_OR
                    ));
                    break;
                case self::FILTER_DC_PAID:
                    //nothing to do here.
                    break;
            }

            if ($this->filters->event_filter !== null) {
                $select->where(['b.' . Event::PK => $this->filters->event_filter]);
            }

            if ($this->filters->payment_type_filter != -1) {
                $select->where->equalTo(
                    'payment_method',
                    $this->filters->payment_type_filter
                );
            }

            if ($this->filters->group_filter !== null) {
                $select->where(['e.' . Group::PK => $this->filters->group_filter]);
            }

            //groups current logged-in user cannot read are not offered: they must not tell who belongs to them
            $readable = $this->accessControl->getGroupScope('group:read', $this->login);
            if (
                $this->filters->member_group_filter !== null
                && ($readable === null || in_array($this->filters->member_group_filter, $readable, strict: true))
            ) {
                //members of the group and of its direct subgroups, as in members list
                $members = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'gm');
                $members->columns([Adherent::PK]);
                $members->join(
                    ['gs' => PREFIX_DB . Group::TABLE],
                    'gs.' . Group::PK . ' = gm.' . Group::PK,
                    []
                );
                $members->where(new PredicateSet(
                    [
                        new Predicate\Operator('gs.' . Group::PK, '=', $this->filters->member_group_filter),
                        new Predicate\Operator('gs.parent_group', '=', $this->filters->member_group_filter)
                    ],
                    PredicateSet::OP_OR
                ));
                $select->where(new Predicate\In('b.' . Adherent::PK, $members));
            }

            $scope = $this->accessControl->getGroupScope('events:bookings', $this->login);
            if ($scope !== null) {
                //members see their own bookings, group managers also the ones on events of groups they manage
                $set = [
                    new Predicate\Operator(
                        'a.' . Adherent::PK,
                        '=',
                        $this->login->id
                    )
                ];

                if (count($scope)) {
                    $set[] = new Predicate\In(
                        'e.' . Group::PK,
                        $scope
                    );
                }

                $select->where(
                    new PredicateSet(
                        $set,
                        PredicateSet::OP_OR
                    )
                );
            }

            if (count($this->filters->selected)) {
                $select->where([Booking::PK => $this->filters->selected]);
            }
        } catch (\Exception $e) {
            Analog::log(
                __METHOD__ . ' | ' . $e->getMessage(),
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    private function buildOrderClause(): array
    {
        $columns = match ($this->filters->orderby) {
            self::ORDERBY_EVENT => ['e.name'],
            self::ORDERBY_MEMBER => ['a.nom_adh', 'a.prenom_adh'],
            self::ORDERBY_PAID => ['b.is_paid'],
            default => ['b.booking_date'],
        };
        $direction = $this->filters->getDirection();
        return array_map(fn(string $column): string => $column . ' ' . $direction, $columns);
    }

    /**
     * Get the number of attendees of all selected bookings
     */
    public function getPeople(): int
    {
        return $this->people;
    }

    /**
     * Get sum
     */
    public function getSum(): float
    {
        return $this->sum;
    }
}
