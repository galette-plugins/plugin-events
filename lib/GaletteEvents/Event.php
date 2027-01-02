<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents;

use ArrayObject;
use Galette\Access\AccessControl;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Features\AccessControlled;
use Galette\Interfaces\AccessSubjectInterface;
use Galette\Util\Currency;
use GaletteEvents\Repository\Events;
use Analog\Analog;
use Laminas\Db\Sql\Expression;

/**
 * Event entity
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Event implements AccessSubjectInterface
{
    use AccessControlled;
    use EntityTrait;

    public const string TABLE = 'events';
    public const string PK = 'id_event';
    /** @var array<string> */
    private array $errors = [];

    private ?int $id = null;
    private string $name = '';
    private string $address = '';
    private string $zip = '';
    private string $town = '';
    private ?string $country = null;
    private string $begin_date;
    private string $end_date;
    private ?string $begin_time = null;
    private ?string $end_time = null;
    private ?string $creation_date = null;
    private bool $open = true;
    private bool $public = false;
    private ?int $group = null;
    private string $summary = '';
    private string $comment = '';
    private ?string $color = null;
    private ?int $capacity = null;
    private ?string $booking_deadline = null;
    private ?float $price = null;
    private ?string $stored_begin_date = null;

    /** Greatest number of attendees that can be set */
    private const int MAX_CAPACITY = 1000000;
    /** Maximum length of the summary, as stored */
    public const int SUMMARY_LENGTH = 255;
    /** Length of the excerpt of the comment, shown when there is no summary */
    private const int EXCERPT_LENGTH = 160;

    /** @var ?array<int, array<string, mixed>> Linked activities, null until they are needed */
    private ?array $activities = null;

    /**
     * Default constructor
     *
     * @param Db                                  $zdb           Database instance
     * @param Login                               $login         Login instance
     * @param History                             $history       History instance
     * @param ObjectFactory                       $factory       Object factory
     * @param AccessControl                       $accessControl Access control
     * @param Currency                            $currency      Currency of the instance
     * @param null|int|ArrayObject<string, mixed> $args          Either a ResultSet row or its id for to load
     *                                                           a specific event, or null to just
     *                                                           instanciate object
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly History $history,
        private readonly ObjectFactory $factory,
        private readonly AccessControl $accessControl,
        private readonly Currency $currency,
        int|ArrayObject|null $args = null
    ) {
        if (is_int($args)) {
            $this->load($args);
        } elseif ($args !== null) {
            $this->loadFromRS($args);
        } else {
            $now = date('Y-m-d');
            $this->begin_date = $now;
            $this->end_date = $now;
            $this->activities = [];
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string, mixed> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->id = (int)$r['id_event'];
        $this->name = $r['name'];
        $this->address = $r['address'];
        $this->zip = $r['zip'];
        $this->town = $r['town'];
        $this->country = $r['country'];
        $this->begin_date = $r['begin_date'];
        $this->stored_begin_date = $this->begin_date;
        $this->end_date = $r['end_date'];
        $this->begin_time = $this->loadTime($r['begin_time']);
        $this->end_time = $this->loadTime($r['end_time']);
        $this->creation_date = $r['creation_date'];
        $this->open = (bool)$r['is_open'];
        $this->public = (bool)$r['is_public'];
        $this->group = $r['id_group'] === null ? null : (int)$r['id_group'];
        $this->summary = $r['summary'] ?? '';
        $this->comment = $r['comment'] ?? '';
        $this->color = $r['color'];
        $this->capacity = $r['capacity'] === null ? null : (int)$r['capacity'];
        $this->booking_deadline = $r['booking_deadline'];
        $this->price = $r['price'] === null ? null : (float)$r['price'];
        //loaded when they are needed: lists do not show them
        $this->activities = null;
    }

    /**
     * Check posted values validity
     *
     * @param array<string, mixed> $values All values to check, basically the $_POST array
     *                                     after sending the form
     */
    public function check(array $values): bool
    {
        $this->errors = [];

        //the form of staff members offers one choice: every member, a group, or public pages
        if (isset($values['visibility'])) {
            if ($values['visibility'] === 'group' && empty($values['group'])) {
                $this->errors[] = _T('Please choose the group that can see the event', 'events');
            }
            if ($values['visibility'] !== 'group') {
                unset($values['group']);
            }
            if ($values['visibility'] === 'public') {
                $values['public'] = '1';
            } else {
                unset($values['public']);
            }
        }

        if (empty($values['begin_date'])) {
            $this->errors[] = _T('Begin date is mandatory', 'events');
        } else {
            $labels = [
                'begin_date'    => _T('Begin date', 'events'),
                'end_date'      => _T('End date', 'events'),
            ];
            foreach ($labels as $datefield => $label) {
                if (isset($values[$datefield])) {
                    $date = $this->parseDate((string)$values[$datefield], $label);
                    if ($date !== null) {
                        $this->$datefield = $date;
                    }
                }
            }

            if (!isset($values['end_date'])) {
                $this->end_date = $this->begin_date;
            } elseif (!count($this->errors)) {
                $dend = new \DateTime($this->end_date);
                $dbegin = new \DateTime($this->begin_date);
                if ($dend < $dbegin) {
                    $this->errors[] = _T('End date must be later or equal to begin date', 'events');
                }
            }
        }

        $this->checkTimes($values);
        $this->checkLimits($values);
        if (isset($values['price'])) {
            $this->price = $this->checkPrice((string)$values['price'], $this->price);
        }

        if (empty($values['name'])) {
            $this->errors[] = _T('Name is mandatory', 'events');
        } else {
            $this->name = $values['name'];
        }

        //group managers choose one of the groups they manage
        $scope = $this->getGroupScope('events:edit', $this->login);
        if ($scope === null) {
            if (isset($values['group']) && !empty($values['group'])) {
                $this->group = (int)$values['group'];
            } else {
                $this->group = null;
            }
        } else {
            if (
                empty($values['group'])
                || !in_array((int)$values['group'], $scope, strict: true)
            ) {
                $this->errors[] = _T('Please select a group you own!', 'events');
            } else {
                $this->group = (int)$values['group'];
            }
        }

        $otherfields = [
            'address',
            'zip',
            'town',
            'country',
            'comment',
            'color'
        ];
        foreach ($otherfields as $otherfield) {
            if (isset($values[$otherfield])) {
                $this->$otherfield = $values[$otherfield];
            }
        }

        if (isset($values['summary'])) {
            $this->summary = trim((string)$values['summary']);
            if (mb_strlen($this->summary) > self::SUMMARY_LENGTH) {
                $this->errors[] = sprintf(
                    //TRANS: %1$s is the maximum number of characters
                    _T('Summary cannot be longer than %1$s characters', 'events'),
                    self::SUMMARY_LENGTH
                );
            }
        }

        $this->checkActivities($values);

        if (isset($values['open'])) {
            $this->open = true;
        } else {
            $this->open = false;
        }

        //events of a group are not visible to every member: they cannot be shown to anyone
        $this->public = isset($values['public']);
        if ($this->public && $this->group !== null) {
            $this->errors[] = _T('An event restricted to a group cannot be public', 'events');
        }

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been threw attempting to edit/store an event' . "\n"
                . print_r($this->errors, return: true),
                Analog::ERROR
            );
            return false;
        } else {
            Analog::log(
                'Event checked successfully.',
                Analog::DEBUG
            );
            return true;
        }
    }

    /**
     * Check posted times
     *
     * Events without begin time last all day; an end time requires a begin time.
     *
     * @param array<string, mixed> $values Posted values
     */
    private function checkTimes(array $values): void
    {
        //times typed before the event has been switched to all day are ignored
        if (isset($values['all_day'])) {
            $this->begin_time = null;
            $this->end_time = null;
            return;
        }

        $labels = [
            'begin_time'    => _T('Begin time', 'events'),
            'end_time'      => _T('End time', 'events'),
        ];
        foreach ($labels as $timefield => $label) {
            if (!isset($values[$timefield])) {
                continue;
            }
            $value = trim((string)$values[$timefield]);
            if ($value === '') {
                $this->$timefield = null;
                continue;
            }
            //DateTime would accept overflowing values such as 25:00
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value)) {
                $this->errors[] = sprintf(
                    //TRANS: %1$s is the expected time format, %2$s is the field label
                    _T('- Wrong time format (%1$s) for %2$s!', 'events'),
                    'HH:MM',
                    $label
                );
                continue;
            }
            $this->$timefield = substr($value, 0, 5);
        }

        if ($this->end_time !== null && $this->begin_time === null) {
            $this->errors[] = _T('End time requires a begin time', 'events');
        } elseif (
            $this->end_time !== null
            && $this->begin_date === $this->end_date
            && $this->end_time < $this->begin_time
        ) {
            $this->errors[] = _T('End time must be later or equal to begin time', 'events');
        }
    }

    /**
     * Check posted limits: maximum number of attendees, and last day to book
     *
     * @param array<string, mixed> $values Posted values
     */
    private function checkLimits(array $values): void
    {
        if (isset($values['capacity'])) {
            $capacity = trim((string)$values['capacity']);
            if ($capacity === '') {
                $this->capacity = null;
            } elseif (ctype_digit($capacity) && (int)$capacity > 0 && (int)$capacity <= self::MAX_CAPACITY) {
                $this->capacity = (int)$capacity;
            } else {
                $this->errors[] = _T('Maximum number of attendees must be a positive number', 'events');
            }
        }

        if (isset($values['booking_deadline'])) {
            $deadline = trim((string)$values['booking_deadline']);
            //stored deadline is kept when typed one is not a date: form would lose it otherwise
            $this->booking_deadline = $deadline === ''
                ? null
                : $this->parseDate($deadline, _T('Booking deadline', 'events')) ?? $this->booking_deadline;
        }
        if ($this->booking_deadline !== null && $this->booking_deadline > $this->begin_date) {
            $this->errors[] = _T('Booking deadline must be earlier or equal to begin date', 'events');
        }
    }

    /**
     * Check posted activities
     *
     * @param array<string, mixed> $values Posted values
     */
    private function checkActivities(array $values): void
    {
        //the form posts every linked activity: posted list replaces the current one
        $detached = null;
        if (
            isset($values['remove_activity'])
            && !empty($values['detach_activity'])
        ) {
            $detached = (int)$values['detach_activity'];
        }

        $current = $this->getActivities();
        $activities = [];
        foreach ($values['activities_ids'] ?? [] as $row => $activity_id) {
            $activity_id = (int)$activity_id;
            $status = (int)($values['activities_status'][$row] ?? Activity::YES);
            if (
                $activity_id === $detached || !in_array(
                    $status,
                    [Activity::NO, Activity::YES, Activity::REQUIRED],
                    strict: true
                )
            ) {
                continue;
            }
            //already linked activities stay, even if they have been deactivated since
            $activity = $current[$activity_id]['activity'] ?? $this->getActiveActivity($activity_id);
            if ($activity !== null) {
                $price = $current[$activity_id]['price'] ?? null;
                $activities[$activity_id] = [
                    'activity'  => $activity,
                    'status'    => $status,
                    'price'     => isset($values['activities_prices'][$row])
                        ? $this->checkPrice((string)$values['activities_prices'][$row], $price)
                        : $price
                ];
            }
        }

        if (
            isset($values['add_activity'])
            && !empty($values['attach_activity'])
            && !isset($activities[(int)$values['attach_activity']])
        ) {
            $activity = $this->getActiveActivity((int)$values['attach_activity']);
            if ($activity !== null) {
                $activities[(int)$values['attach_activity']] = [
                    'activity'  => $activity,
                    'status'    => Activity::YES,
                    'price'     => null
                ];
            }
        }
        $this->activities = $activities;
    }

    /**
     * Check a posted price
     *
     * @param string $value   Posted price, empty when there is none
     * @param ?float $current Current price, accepted whatever its decimals are
     */
    private function checkPrice(string $value, ?float $current): ?float
    {
        //accept comma as decimal separator
        $value = strtr(trim($value), ',', '.');
        if ($value === '') {
            return null;
        }
        if (!is_numeric($value) || (float)$value < 0) {
            $this->errors[] = _T('Prices must be positive numbers', 'events');
            return $current;
        }
        $error = $this->currency->checkDecimals((float)$value, $current);
        if ($error !== null) {
            //refused value must not be accepted by a later check, as a known one
            $this->errors[] = $error;
            return $current;
        }
        return (float)$value;
    }

    /**
     * Get price per person, without activities: null when it is not set, 0 when event is free
     */
    public function getPrice(): ?float
    {
        return $this->price;
    }

    /**
     * Calculate the amount of a booking from prices
     *
     * @param int       $people     Number of persons
     * @param list<int> $activities Chosen activities
     *
     * @return ?float null when none of the prices is set
     */
    public function getAmount(int $people, array $activities): ?float
    {
        $prices = [$this->price];
        foreach ($this->getOfferedActivities() as $aid => $entry) {
            if (in_array((int)$aid, $activities, strict: true)) {
                $prices[] = $entry['price'];
            }
        }
        $prices = array_filter($prices, fn(?float $price): bool => $price !== null);
        return $prices === [] ? null : round($people * array_sum($prices), 2);
    }

    /**
     * Get maximum number of attendees, null when there is none
     */
    public function getCapacity(): ?int
    {
        return $this->capacity;
    }

    /**
     * Get last day to book, as Y-m-d, null when there is none
     */
    public function getBookingDeadline(): ?string
    {
        return $this->booking_deadline;
    }

    /**
     * Get number of booked places
     */
    public function countPeople(): int
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->columns(['people' => new Expression('SUM(COALESCE(number_people, 1))')]);
        $select->where([self::PK => $this->id]);
        return (int)($this->zdb->execute($select)->current()['people'] ?? 0);
    }

    /**
     * Get number of places left, null when they are not limited
     */
    public function getPlacesLeft(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->countPeople());
    }

    /**
     * Are all the places booked?
     */
    public function isFull(): bool
    {
        return $this->getPlacesLeft() === 0;
    }

    /**
     * Are there more attendees than the event allows?
     */
    public function isOverbooked(): bool
    {
        return $this->capacity !== null && $this->countPeople() > $this->capacity;
    }

    /**
     * Time as stored in the database, without seconds
     *
     * @param ?string $value Stored time
     */
    private function loadTime(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 5);
    }

    /**
     * Store the event
     */
    public function store(): void
    {
        $this->transactional(function (): void {
            $values = [
                'name'                  => $this->name,
                'address'               => $this->address,
                'zip'                   => $this->zip,
                'town'                  => $this->town,
                'country'               => ($this->country ?: new Expression('NULL')),
                'begin_date'            => $this->begin_date,
                'end_date'              => $this->end_date,
                'begin_time'            => ($this->begin_time ?? new Expression('NULL')),
                'end_time'              => ($this->end_time ?? new Expression('NULL')),
                'is_open'               => (int)$this->open,
                'is_public'             => (int)$this->public,
                Group::PK               => ($this->group ?: new Expression('NULL')),
                'summary'               => ($this->summary !== '' ? $this->summary : new Expression('NULL')),
                'comment'               => $this->comment,
                'color'                 => $this->color,
                'capacity'              => ($this->capacity ?? new Expression('NULL')),
                'booking_deadline'      => ($this->booking_deadline ?? new Expression('NULL')),
                'price'                 => ($this->price ?? new Expression('NULL'))
            ];

            if ($this->id === null) {
                //we're inserting a new event
                $this->creation_date = date("Y-m-d");
                $values['creation_date'] = $this->creation_date;

                $insert = $this->zdb->insert($this->getTableName());
                $insert->values($values);
                $add = $this->zdb->execute($insert);
                if ($add->count() === 0) {
                    $this->history->add(_T("Fail to add new event.", "events"));
                    throw new \RuntimeException(
                        'An error occurred inserting new event!'
                    );
                }
                $this->id = $this->getLastInsertId();

                // logging
                $this->history->add(
                    _T("Event added", "events"),
                    $this->name
                );
            } else {
                //we're editing an existing event
                $update = $this->zdb->update($this->getTableName());
                $update
                    ->set($values)
                    ->where([self::PK => $this->id]);

                $edit = $this->zdb->execute($update);

                //edit == 0 does not mean there were an error, but that there
                //were nothing to change
                if ($edit->count() > 0) {
                    $this->history->add(
                        _T("Event updated", "events"),
                        $this->name
                    );
                }
            }

            $this->resetReminders();
            $this->storeActivities();
        });
        $this->stored_begin_date = $this->begin_date;
    }

    /**
     * Attendees are reminded again once the event has been moved to another day
     */
    private function resetReminders(): void
    {
        if ($this->stored_begin_date === null || $this->stored_begin_date === $this->begin_date) {
            return;
        }
        $update = $this->zdb->update(EVENTS_PREFIX . Booking::TABLE);
        $update->set(['reminder_date' => new Expression('NULL')])->where([self::PK => $this->id]);
        $this->zdb->execute($update);
    }

    /**
     * Get what attendees are told about when it changes: when and where event takes place
     *
     * @return array{string, string}
     */
    public function getAnnounced(): array
    {
        return [$this->getPeriod(), $this->getLocation()];
    }

    /**
     * Turn the event into a new one, with the same information and activities, but without bookings
     */
    public function duplicate(): self
    {
        //deactivated activities cannot be attached to a new event
        $this->activities = array_filter(
            $this->getActivities(),
            fn(array $entry): bool => $entry['activity']->isActive()
        );
        $this->id = null;
        $this->creation_date = null;
        $this->stored_begin_date = null;
        //event is duplicated to take place on other dates
        $this->booking_deadline = null;
        return $this;
    }

    /**
     * Attach an activity to the event; it has to be stored
     *
     * @param Activity $activity Activity
     * @param int      $status   One of Activity::NO, Activity::YES or Activity::REQUIRED
     */
    public function attachActivity(Activity $activity, int $status = Activity::YES): self
    {
        $activities = $this->getActivities();
        $activities[(int)$activity->getId()] = [
            'activity'  => $activity,
            'status'    => $status,
            'price'     => null
        ];
        $this->activities = $activities;
        return $this;
    }

    /**
     * Get an activity that can be attached to the event
     *
     * @param int $id Activity ID
     */
    private function getActiveActivity(int $id): ?Activity
    {
        try {
            $activity = $this->factory->make(Activity::class, ['args' => $id]);
        } catch (NotFoundException) {
            return null;
        }
        return $activity->isActive() ? $activity : null;
    }

    /**
     * Store activities linked to the event, compared to the stored ones
     */
    private function storeActivities(): void
    {
        $table = EVENTS_PREFIX . 'activitiesevents';

        $stored = [];
        $select = $this->zdb->select($table);
        $select->where([self::PK => $this->id]);
        foreach ($this->zdb->execute($select) as $row) {
            $stored[(int)$row[Activity::PK]] = [
                'status'    => (int)$row['status'],
                'price'     => $row['price'] === null ? null : (float)$row['price']
            ];
        }

        $activities = $this->getActivities();
        $counts = ['added' => 0, 'updated' => 0, 'removed' => 0];
        foreach ($activities as $aid => $data) {
            $link = ['status' => (int)$data['status'], 'price' => $data['price']];
            $values = ['price' => $link['price'] ?? new Expression('NULL')] + $link;
            if (!isset($stored[$aid])) {
                $insert = $this->zdb->insert($table);
                $insert->values($values + [
                    self::PK        => $this->id,
                    Activity::PK    => $aid
                ]);
                $this->zdb->execute($insert);
                ++$counts['added'];
            } elseif ($stored[$aid] !== $link) {
                $update = $this->zdb->update($table);
                $update->set($values)->where([
                    self::PK        => $this->id,
                    Activity::PK    => $aid
                ]);
                $this->zdb->execute($update);
                ++$counts['updated'];
            }
        }

        foreach (array_keys($stored) as $aid) {
            if (!isset($activities[$aid])) {
                $delete = $this->zdb->delete($table);
                $delete->where([
                    self::PK        => $this->id,
                    Activity::PK    => $aid
                ]);
                $this->zdb->execute($delete);
                ++$counts['removed'];
            }
        }

        foreach ($counts as $action => $count) {
            if ($count > 0) {
                Analog::log(
                    sprintf('%1$s activities %2$s', $count, $action),
                    Analog::INFO
                );
            }
        }
    }

    /**
     * Get event id
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Get event name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get event address
     */
    public function getAddress(): string
    {
        return $this->address;
    }

    /**
     * Get event zip
     */
    public function getZip(): string
    {
        return $this->zip;
    }

    /**
     * Get event town
     */
    public function getTown(): string
    {
        return $this->town;
    }

    /**
     * Get event country
     */
    public function getCountry(): ?string
    {
        return $this->country;
    }

    /**
     * Get event group
     */
    public function getGroup(): ?int
    {
        return $this->group;
    }

    /**
     * Get group name
     */
    public function getGroupName(): string
    {
        $name = '-';
        if ($this->group) {
            $group = $this->factory->make(Group::class, ['args' => $this->group]);
            $name = $group->getFullName();
        }
        return $name;
    }

    /**
     * Get creation date, as Y-m-d
     */
    public function getCreationDate(): string
    {
        return $this->creation_date ?? '';
    }

    /**
     * Get begin date, as Y-m-d
     */
    public function getBeginDate(): string
    {
        return $this->begin_date;
    }

    /**
     * Get end date, as Y-m-d
     */
    public function getEndDate(): string
    {
        return $this->end_date;
    }

    /**
     * Get begin time, as H:i, if any
     */
    public function getBeginTime(): ?string
    {
        return $this->begin_time;
    }

    /**
     * Get end time, as H:i, if any
     */
    public function getEndTime(): ?string
    {
        return $this->end_time;
    }

    /**
     * Does the event last all day long?
     */
    public function isAllDay(): bool
    {
        return $this->begin_time === null;
    }

    /**
     * Get event bounds, as calendar views expect them
     *
     * Events with a begin time but no end time end at the end of their
     * last day when they last several days, and have no end otherwise.
     *
     * @param bool $exclusive All day events end the day after their last one
     *
     * @return array{start: string, end: ?string, allDay: bool}
     */
    public function getCalendarBounds(bool $exclusive = true): array
    {
        if ($this->isAllDay()) {
            $end = new \DateTime($this->end_date);
            if ($exclusive) {
                $end->modify('+1 day');
            }
            return ['start' => $this->begin_date, 'end' => $end->format('Y-m-d'), 'allDay' => true];
        }

        $end = null;
        if ($this->end_time !== null) {
            $end = $this->end_date . 'T' . $this->end_time;
        } elseif ($this->end_date !== $this->begin_date) {
            $end = (new \DateTime($this->end_date))->modify('+1 day')->format('Y-m-d\\TH:i');
        }
        return ['start' => $this->begin_date . 'T' . $this->begin_time, 'end' => $end, 'allDay' => false];
    }

    /**
     * Get event period, for display
     *
     * What both ends share is not repeated: "2026-11-05 18:30 – 20:00",
     * "2026-11-02 – 2026-11-03"; an all day event of one day is just its date.
     */
    public function getPeriod(): string
    {
        $format = __('Y-m-d');
        $begin = (new \DateTime($this->begin_date))->format($format);
        $end = (new \DateTime($this->end_date))->format($format);
        if ($this->begin_time !== null) {
            $begin .= ' ' . $this->begin_time;
        }

        if ($this->begin_date === $this->end_date) {
            return $this->end_time === null || $this->end_time === $this->begin_time
                ? $begin
                : $begin . ' – ' . $this->end_time;
        }

        if ($this->end_time !== null) {
            $end .= ' ' . $this->end_time;
        }
        return $begin . ' – ' . $end;
    }

    /**
     * Is activity required
     *
     * @param int $activity Activity ID
     */
    public function isActivityRequired(int $activity): bool
    {
        return $this->getActivities()[$activity]['status'] == Activity::REQUIRED;
    }

    /**
     * Does current event propose activity
     *
     * @param int $activity Activity ID
     */
    public function hasActivity(int $activity): bool
    {
        return $this->getActivities()[$activity]['status'] != Activity::NO;
    }

    /**
     * Has event been flagged as open?
     * Unlike isOpen(), whatever its dates
     */
    public function isOpenFlag(): bool
    {
        return $this->open;
    }

    /**
     * Is event published on public pages?
     */
    public function isPublic(): bool
    {
        return $this->public;
    }

    /**
     * Is event open?
     * Will return false once the begin date has been exceeded
     */
    public function isOpen(): bool
    {
        if ($this->open && ($this->booking_deadline === null || $this->booking_deadline >= date('Y-m-d'))) {
            try {
                $date = new \DateTime($this->begin_date);
                $now  = new \DateTime();
                $now->setTime(0, 0);
                return $date >= $now;
            } catch (\Exception) {
                //no begin date, or invalid date...
                return true;
            }
        }
        return false;
    }

    /**
     * Get activities list
     *
     * @return array<int, array<string, mixed>>
     */
    public function availableActivities(): array
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Activity::TABLE, 'ac');
        $select->where->equalTo('is_active', 1);
        $results = $this->zdb->execute($select);

        $linked = $this->getActivities();
        $activities = [];
        foreach ($results as $result) {
            if (!isset($linked[$result[Activity::PK]])) {
                $activities[] = $result;
            }
        }

        return $activities;
    }

    /**
     * Load linked activities
     */
    public function loadActivities(): void
    {
        $this->activities = [];
        if ($this->id === null) {
            return;
        }
        $select = $this->zdb->select(EVENTS_PREFIX . 'activitiesevents', 'ace');
        //activities are loaded along with their links
        $select->join(
            ['ac' => PREFIX_DB . EVENTS_PREFIX . Activity::TABLE],
            'ace.' . Activity::PK . ' = ac.' . Activity::PK,
            ['name', 'is_active', 'creation_date', 'comment']
        );
        $select->where(['ace.' . self::PK => $this->id]);
        $results = $this->zdb->execute($select);
        foreach ($results as $result) {
            $this->activities[$result[Activity::PK]] = [
                'activity'  => $this->factory->make(Activity::class, ['args' => $result]),
                'status'    => $result['status'],
                'price'     => $result['price'] === null ? null : (float)$result['price']
            ];
        }
    }


    /**
     * Get linked activities
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActivities(): array
    {
        if ($this->activities === null) {
            $this->loadActivities();
        }
        return $this->activities ?? [];
    }

    /**
     * Get activities that are offered: others are linked to the event as well
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOfferedActivities(): array
    {
        return array_filter(
            $this->getActivities(),
            fn(array $activity): bool => (int)$activity['status'] !== Activity::NO
        );
    }

    /**
     * Get location, from non empty address parts
     */
    public function getLocation(): string
    {
        $town = trim($this->getZip() . ' ' . $this->getTown());
        return implode(', ', array_filter(
            [trim($this->getAddress()), $town, trim($this->getCountry() ?? '')],
            fn(string $part): bool => $part !== ''
        ));
    }

    /**
     * Get summary
     */
    public function getSummary(): string
    {
        return $this->summary;
    }

    /**
     * Get the short text that presents the event in lists
     *
     * Its summary, or else the beginning of its comment, cut between two words.
     */
    public function getShortDescription(): string
    {
        if ($this->summary !== '') {
            return $this->summary;
        }

        $text = trim((string)preg_replace('/\s+/u', ' ', $this->comment));
        if (mb_strlen($text) <= self::EXCERPT_LENGTH) {
            return $text;
        }
        $text = mb_substr($text, 0, self::EXCERPT_LENGTH + 1);
        $space = mb_strrpos($text, ' ');
        return rtrim(mb_substr($text, 0, $space ?: self::EXCERPT_LENGTH), ' ,.;:') . '…';
    }

    /**
     * Get comment
     */
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * Get color
     */
    public function getColor(): string
    {
        return $this->color ?? '';
    }

    /**
     * Can member edit event
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        return $this->isGranted('events:edit', $login);
    }

    /**
     * Can member see event
     *
     * As in the calendar: events that are public or of one of their groups,
     * and the ones they have booked, whatever their state.
     *
     * @param Login $login Login instance
     */
    public function canShow(Login $login): bool
    {
        if (Events::isVisible($this->group, Viewer::fromLogin($login, $this->zdb))) {
            return true;
        }

        $select = $this->zdb->select(EVENTS_PREFIX . Booking::TABLE);
        $select->where([
            self::PK        => $this->id,
            Adherent::PK    => $login->id
        ]);
        return $this->zdb->execute($select)->count() > 0;
    }

    /**
     * Can member create an event, on every group or on one of the groups they manage
     *
     * @param Login $login Login instance
     */
    public function canCreate(Login $login): bool
    {
        return $this->getGroupScope('events:edit', $login) !== [];
    }

    /**
     * Get the member the event belongs to: none
     */
    public function getOwnerId(): ?int
    {
        return null;
    }

    /**
     * Get identifiers of the groups the event belongs to
     *
     * @return array<int>
     */
    public function getGroupsIds(): array
    {
        return $this->group !== null ? [$this->group] : [];
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Get errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get foreground color for current background color: black or white, whichever contrasts most
     *
     * @return string Empty if event has no color
     */
    public function getForegroundColor(): string
    {
        $color = ltrim($this->getColor(), '#');
        if ($color === '') {
            return '';
        }

        //relative luminance, as defined by WCAG
        $luminance = 0;
        foreach ([0.2126, 0.7152, 0.0722] as $position => $weight) {
            $channel = hexdec(substr($color, $position * 2, 2)) / 255;
            $luminance += $weight * ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
        }
        //contrast is the same with black and white at 0.179: always 4.5 at least
        return $luminance > 0.179 ? 'black' : 'white';
    }
}
