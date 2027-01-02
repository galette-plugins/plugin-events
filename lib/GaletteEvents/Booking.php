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
use Galette\Entity\PaymentType;
use Galette\Features\AccessControlled;
use Galette\Interfaces\AccessSubjectInterface;
use Galette\Util\Currency;
use Analog\Analog;
use GaletteEvents\Repository\Events;
use Laminas\Db\Sql\Expression;

/**
 * Booking entity
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Booking implements AccessSubjectInterface
{
    use AccessControlled;
    use EntityTrait;

    public const string TABLE = 'bookings';
    public const string PK = 'id_booking';
    /** @var array<string> */
    private array $errors = [];

    private ?int $id = null;
    private ?int $event = null;
    private ?int $member = null;
    private ?Event $event_entity = null;
    private ?Adherent $member_entity = null;
    private string $date = '';
    private bool $paid = false;
    private ?float $amount = null;
    //amount as stored in database
    private ?float $stored_amount = null;
    private int $payment_method = PaymentType::OTHER;
    private ?string $bank_name = null;
    private ?string $check_number = null;
    private int $number_people = 1;
    private string $comment = '';

    /** @var array<int, array<string,mixed>> */
    private array $activities = [];
    private ?string $creation_date = null;
    /** @var array<int, int> Number of places the stored booking takes, by event ID */
    private array $stored_places = [];
    /** @var ?array{?int, int, list<int>} Event, number of persons and activities, as stored */
    private ?array $stored_selection = null;
    private ?int $stored_member = null;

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
            $this->date = date('Y-m-d');
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string, mixed> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->id = (int)$r['id_booking'];
        $this->event = (int)$r['id_event'];
        $this->member = (int)$r['id_adh'];
        $this->date = $r['booking_date'];
        $this->paid = (bool)$r['is_paid'];
        $this->amount = $r['payment_amount'] === null ? null : (float)$r['payment_amount'];
        $this->stored_amount = $this->amount;
        $this->payment_method = (int)$r['payment_method'];
        $this->bank_name = $r['bank_name'];
        $this->check_number = $r['check_number'];
        $this->number_people = (int)($r['number_people'] ?? 1);
        $this->comment = $r['comment'] ?? '';
        $this->creation_date = $r['creation_date'];
        $this->stored_places = [$this->event => $this->number_people];
        $this->loadActivities();
        $this->stored_selection = $this->getSelection();
        $this->stored_member = $this->member;
    }

    /**
     * Check posted values validity
     *
     * @param array<string,mixed> $values All values to check, basically the $_POST array
     *                                    after sending the form
     */
    public function check(array $values): bool
    {
        $this->errors = [];

        //event and activities
        if (!isset($values['event']) || empty($values['event']) || $values['event'] == -1) {
            $this->errors[] = _T('Event is mandatory', 'events');
        } else {
            $event_changed = $this->getId() === null || $this->getEventId() !== (int)$values['event'];
            try {
                $event = $this->loadChosenEvent((int)$values['event'], $event_changed);
            } catch (NotFoundException) {
                $event = null;
            }
            if ($event === null || ($event_changed && !$this->canBook($event))) {
                $this->errors[] = _T('This event cannot be booked.', 'events');
            }
            if ($event !== null) {
                $this->useEvent($event);
                $this->checkActivities($event, $values['activities'] ?? []);
            }
        }

        //booking information
        $scope = $this->getGroupScope('events:bookings', $this->login);
        if ($scope === []) {
            //members book for themselves only
            $this->member = $this->login->id;
        } elseif (!isset($values['member']) || empty($values['member'])) {
            $this->errors[] = _T('Member is mandatory', 'events');
        } else {
            $member = (int)$values['member'];
            if (
                $scope !== null
                && $member !== $this->login->id
                && $member !== $this->getMemberId()
            ) {
                //group managers book for members of the groups they manage, on events of those groups
                $group = $this->getEvent()?->getGroup();
                if (!$this->factory->make(Adherent::class, ['args' => $member])->canShow($this->login)) {
                    $this->errors[] = _T("- Please select a member from a group you manage.");
                } elseif ($group === null || !in_array($group, $scope, strict: true)) {
                    $this->errors[] = _T('You can only book other members on events of groups you manage.', 'events');
                }
            }
            $this->member = $member;
        }

        if (isset($values['number_people'])) {
            if ((int)$values['number_people'] > 0) {
                $this->number_people = (int)$values['number_people'];
            } else {
                $this->errors[] = _T('There must be at least one person', 'events');
            }
        }

        $this->checkPlaces();
        $this->checkPayment($values);

        if (isset($values['comment'])) {
            $this->comment = $values['comment'];
        }

        //members do not choose the date of their bookings
        if ($scope !== []) {
            $this->checkDate((string)($values['booking_date'] ?? ''));
        }

        if (count($this->errors) == 0) {
            //check uniqueness
            $select = $this->zdb->select($this->getTableName());
            $select->where([
                Event::PK       => $this->event,
                Adherent::PK    => $this->member
            ]);
            if ($this->id !== null) {
                $select->where->notEqualTo(
                    self::PK,
                    $this->id
                );
            }
            $results = $this->zdb->execute($select);
            if ($results->count()) {
                $this->errors[] = sprintf(
                    //TRANS: first replacement is member name, second is event name
                    _T('A booking already exists for %1$s in %2$s', 'events'),
                    $this->getMember()->sfullname,
                    $this->getEvent()->getName()
                );
            }
        }

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been threw attempting to edit/store a booking' . "\n"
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
     * Load the posted event
     *
     * One that current logged-in user cannot see is as a missing one: nothing about it is
     * to be displayed in the form.
     *
     * @param int  $id      Event ID
     * @param bool $changed Is it another event than the current one?
     *
     * @throws NotFoundException
     */
    private function loadChosenEvent(int $id, bool $changed): Event
    {
        $event = $this->factory->make(Event::class, ['args' => $id]);
        if ($changed && !$event->canShow($this->login)) {
            throw new NotFoundException(sprintf('Event #%1$s is not visible', $id));
        }
        return $event;
    }

    /**
     * Check posted financial information
     *
     * Amount is calculated from prices once attendees, activities or event have changed.
     * Those who manage payments can set another one; the one members may post is ignored.
     *
     * @param array<string,mixed> $values Posted values
     */
    private function checkPayment(array $values): void
    {
        if (!$this->isGranted('events:payments', $this->login)) {
            $this->amount = $this->getAmountToPay();
            return;
        }

        $this->paid = isset($values['paid']);
        if (isset($values['amount'])) {
            $this->checkAmount((string)$values['amount']);
        }
        if (!$this->paid && $this->isAmountProposed((string)($values['proposed_amount'] ?? ''))) {
            //form may have been sent before the amount has followed the last changes
            $this->amount = null;
        }
        if ($this->amount === null && $this->hasSelectionChanged()) {
            $this->amount = $this->getProposedAmount();
        }
        if ($this->paid && $this->amount === null) {
            $this->errors[] = _T('Please specify amount if booking has been paid ;)', 'events');
        }

        if (isset($values['payment_method'])) {
            $this->payment_method = (int)$values['payment_method'];
        }
        if (isset($values['bank_name'])) {
            $this->bank_name = $values['bank_name'];
        }
        if (isset($values['check_number'])) {
            $this->check_number = $values['check_number'];
        }
    }

    /**
     * Is the amount the one the form proposed for a selection that has changed since?
     *
     * @param string $proposed Proposed amount the form was displaying, empty if none
     */
    private function isAmountProposed(string $proposed): bool
    {
        return $this->amount !== null
            && is_numeric($proposed)
            && abs($this->amount - (float)$proposed) < 0.001
            && $this->hasSelectionChanged();
    }

    /**
     * Get what the amount is calculated from: event, number of persons, and chosen activities
     *
     * @return array{?int, int, list<int>}
     */
    private function getSelection(): array
    {
        $checked = array_keys(array_filter($this->activities, fn(array $entry): bool => (bool)$entry['checked']));
        sort($checked);
        return [$this->event, $this->number_people, $checked];
    }

    /**
     * Has anything the amount is calculated from changed since the booking has been stored?
     */
    private function hasSelectionChanged(): bool
    {
        if ($this->stored_selection === null) {
            return true;
        }
        //activities that are no longer offered cannot be chosen: losing them is not a change of the member
        $offered = array_keys($this->getEvent()?->getOfferedActivities() ?? []);
        $comparable = fn(array $selection): array => [
            $selection[0],
            $selection[1],
            array_values(array_intersect($selection[2], $offered))
        ];
        return $comparable($this->getSelection()) !== $comparable($this->stored_selection);
    }

    /**
     * Was the stored amount calculated from prices, rather than entered on an event without any?
     */
    private function wasAmountCalculated(): bool
    {
        [$id, $people, $activities] = $this->stored_selection ?? [null, 0, []];
        if ($id === null) {
            return false;
        }
        $event = $id === $this->event ? $this->getEvent() : $this->factory->make(Event::class, ['args' => $id]);
        return $event?->getAmount($people, $activities) !== null;
    }

    /**
     * Get what the member is told about when it changes: event, persons, activities and amount
     *
     * @return ?array{?int, int, list<int>, ?float} null for a booking that is not stored
     */
    public function getAnnounced(): ?array
    {
        return $this->id === null ? null : [...$this->getSelection(), $this->amount];
    }

    /**
     * Store that the member has been reminded of the event today
     */
    public function storeReminder(): void
    {
        $update = $this->zdb->update($this->getTableName());
        $update->set(['reminder_date' => date('Y-m-d')])->where([self::PK => $this->id]);
        $this->zdb->execute($update);
    }

    /**
     * Get the amount calculated from current prices, null when there are none
     */
    public function getProposedAmount(): ?float
    {
        [, $people, $activities] = $this->getSelection();
        return $this->getEvent()?->getAmount($people, $activities);
    }

    /**
     * Get the amount members have to pay; it does not follow prices until the booking is changed
     */
    public function getAmountToPay(): ?float
    {
        if ($this->paid || !$this->hasSelectionChanged()) {
            return $this->amount;
        }
        //nothing is left to pay once priced activities are no longer chosen
        return $this->getProposedAmount() ?? ($this->wasAmountCalculated() ? null : $this->amount);
    }

    /**
     * Choose an event, a number of persons and activities, without checking them
     *
     * @param Event     $event   Event
     * @param int       $people  Number of persons
     * @param list<int> $checked Chosen activities
     */
    public function select(Event $event, int $people, array $checked): self
    {
        $this->useEvent($event);
        $this->number_people = $people;
        $this->activities = [];
        foreach ($event->getActivities() as $aid => $entry) {
            $this->activities[$aid] = [
                'activity'  => $entry['activity'],
                'checked'   => in_array((int)$aid, $checked, strict: true)
            ];
        }
        return $this;
    }

    /**
     * Can the booking be marked as paid: it has an amount, and is not paid yet
     */
    public function isPayable(): bool
    {
        return !$this->paid && $this->amount !== null;
    }

    /**
     * Mark the booking as paid; it has to be stored
     *
     * @param int $payment_method Payment type ID
     */
    public function markPaid(int $payment_method): self
    {
        if (!$this->isPayable()) {
            throw new \LogicException('Booking #' . $this->id . ' cannot be marked as paid.');
        }
        $this->paid = true;
        $this->payment_method = $payment_method;
        return $this;
    }

    /**
     * Store payment of the booking, unless it has been paid, changed or removed since it has been loaded
     *
     * Other fields are left as is: they may have been changed in the meantime.
     *
     * @return bool False when booking has not been marked as paid
     */
    public function storePayment(): bool
    {
        if (!$this->paid || $this->amount === null) {
            throw new \LogicException('Booking #' . $this->id . ' has not been marked as paid.');
        }
        $update = $this->zdb->update($this->getTableName());
        $update
            ->set([
                'is_paid'           => 1,
                'payment_method'    => $this->payment_method
            ])
            ->where([
                self::PK            => $this->id,
                'is_paid'           => 0,
                'payment_amount'    => $this->amount
            ]);
        if ($this->zdb->execute($update)->count() === 0) {
            return false;
        }
        $this->history->add(
            _T("Booking updated", "events")
        );
        return true;
    }

    /**
     * Does the booking take more places on its event than the stored one?
     */
    private function takesPlaces(): bool
    {
        return $this->number_people > ($this->stored_places[(int)$this->event] ?? 0);
    }

    /**
     * Check there are enough places left; those who manage bookings of the event can exceed its capacity
     */
    private function checkPlaces(): void
    {
        $event = $this->getEvent();
        if ($event === null || !$this->takesPlaces() || $this->canExceed($event)) {
            return;
        }
        $left = $event->getPlacesLeft();
        if ($left === null) {
            return;
        }
        //places already booked can be kept, even if capacity is exceeded
        $left += $this->stored_places[(int)$this->event] ?? 0;
        if ($this->number_people > $left) {
            $this->errors[] = $this->getFullMessage($left);
        }
    }

    /**
     * Can current logged-in user exceed the capacity of an event?
     *
     * @param Event $event Event
     */
    private function canExceed(Event $event): bool
    {
        return $this->accessControl->can(
            permission: 'events:bookings',
            subject: $event,
            login: $this->login
        );
    }

    /**
     * Get the message for a booking that takes too many places
     *
     * @param int $left Places left
     */
    private function getFullMessage(int $left): string
    {
        if ($left <= 0) {
            return _T('Event is full, it cannot be booked anymore.', 'events');
        }
        return str_replace(
            '%1$s',
            (string)$left,
            _Tn(
                singular: 'There is only %1$s place left on this event.',
                plural: 'There are only %1$s places left on this event.',
                count: $left,
                domain: 'events'
            )
        );
    }

    /**
     * Lock the event until the booking is stored, and count its places again
     *
     * Two members may book the last place at the same time: the second one waits here for
     * the first booking to be stored. Bookings are read with a lock, to get their current state
     * and not the one from the beginning of the transaction, nor the one the booking was loaded with.
     *
     * @throws FullEventException
     */
    private function lockPlaces(): void
    {
        $event = $this->zdb->qb()
            ->select('capacity')
            ->from(PREFIX_DB . EVENTS_PREFIX . Event::TABLE)
            ->where(Event::PK . ' = :event')
            ->setParameter('event', $this->event)
            ->forUpdate()
            ->fetchAssociative();
        if ($event === false || $event['capacity'] === null || $this->canExceed($this->getEvent())) {
            return;
        }

        $places = $this->zdb->qb()
            ->select(self::PK, 'number_people')
            ->from(PREFIX_DB . EVENTS_PREFIX . self::TABLE)
            ->where(Event::PK . ' = :event')
            ->setParameter('event', $this->event)
            ->forUpdate()
            ->fetchAllKeyValue();
        $places = array_map(fn(mixed $people): int => (int)($people ?? 1), $places);
        //places the booking currently takes on the event, that may have changed since it has been loaded
        $stored = $this->id !== null ? ($places[$this->id] ?? 0) : 0;
        if ($this->number_people <= $stored) {
            return;
        }

        //places already booked can be kept, even if capacity is exceeded
        $left = max($stored, (int)$event['capacity'] - (array_sum($places) - $stored));
        if ($this->number_people > $left) {
            throw new FullEventException($this->getFullMessage($left));
        }
    }

    /**
     * Check booking date
     *
     * @param string $value Posted date
     */
    private function checkDate(string $value): void
    {
        if ($value === '') {
            $this->errors[] = _T('Booking date is mandatory!', 'events');
            return;
        }
        $date = $this->parseDate($value, __('booking date', 'events'));
        if ($date !== null) {
            $this->date = $date;
        }
    }

    /**
     * Check activities of the booking against the ones of its event
     *
     * @param Event        $event   Booked event
     * @param array<mixed> $checked Checked activities identifiers
     */
    private function checkActivities(Event $event, array $checked): void
    {
        $activities = $event->getActivities();
        foreach ($activities as $aid => $entry) {
            if (
                $event->isActivityRequired($aid)
                && !in_array($aid, $checked)
            ) {
                $this->errors[] = sprintf(
                    //TRANS: %1$s is activity name
                    _T('%1$s is mandatory for this event!', 'events'),
                    $entry['activity']->getName()
                );
            } else {
                $act = [
                    'activity'  => $entry['activity'],
                    'checked'   => in_array($aid, $checked)
                ];
                $this->activities[$aid] = $act;
            }
        }
        foreach (array_keys($this->activities) as $aid) {
            if (!isset($activities[$aid])) {
                unset($this->activities[$aid]);
            }
        }
    }

    /**
     * Store the booking
     */
    public function store(): void
    {
        $this->transactional(function (): void {
            $this->lockPlaces();

            $values = [
                Event::PK           => $this->event,
                Adherent::PK        => $this->member,
                'booking_date'      => $this->date,
                'is_paid'           => (int)$this->paid,
                'payment_method'    => $this->payment_method,
                'payment_amount'    => $this->amount,
                'bank_name'         => $this->bank_name,
                'check_number'      => $this->check_number,
                'number_people'     => $this->number_people,
                'comment'           => $this->comment
            ];

            if ($this->id === null) {
                //we're inserting a new booking
                $this->creation_date = date("Y-m-d");
                $values['creation_date'] = $this->creation_date;

                $insert = $this->zdb->insert($this->getTableName());
                $insert->values($values);
                $add = $this->zdb->execute($insert);
                if ($add->count() === 0) {
                    $this->history->add(_T("Fail to add new booking.", "events"));
                    throw new \RuntimeException(
                        'An error occurred inserting new booking!'
                    );
                }
                $this->id = $this->getLastInsertId();

                // logging
                $this->history->add(
                    _T("Booking added", "events"),
                    $this->getEvent()->getName()
                );
            } else {
                //we're editing an existing booking
                if ($this->event !== ($this->stored_selection[0] ?? null) || $this->member !== $this->stored_member) {
                    //whoever has been reminded, it was of something else
                    $values['reminder_date'] = new Expression('NULL');
                }
                $update = $this->zdb->update($this->getTableName());
                $update
                    ->set($values)
                    ->where([self::PK => $this->id]);

                $edit = $this->zdb->execute($update);

                //edit == 0 does not mean there were an error, but that there
                //were nothing to change
                if ($edit->count() > 0) {
                    $this->history->add(
                        _T("Booking updated", "events")
                    );
                }
            }

            $this->storeActivities();
        });
        $this->stored_amount = $this->amount;
        $this->stored_places = [(int)$this->event => $this->number_people];
        $this->stored_selection = $this->getSelection();
        $this->stored_member = $this->member;
    }

    /**
     * Store activities of the booking, compared to the stored ones
     */
    private function storeActivities(): void
    {
        $table = EVENTS_PREFIX . 'activitiesbookings';

        $stored = [];
        $select = $this->zdb->select($table);
        $select->where([self::PK => $this->id]);
        foreach ($this->zdb->execute($select) as $row) {
            $stored[(int)$row[Activity::PK]] = (bool)$row['checked'];
        }

        $counts = ['added' => 0, 'updated' => 0, 'removed' => 0];
        foreach ($this->activities as $aid => $data) {
            $checked = (bool)$data['checked'];
            if (!isset($stored[$aid])) {
                $insert = $this->zdb->insert($table);
                $insert->values([
                    self::PK        => $this->id,
                    Activity::PK    => $aid,
                    'checked'       => (int)$checked
                ]);
                $this->zdb->execute($insert);
                ++$counts['added'];
            } elseif ($stored[$aid] !== $checked) {
                $update = $this->zdb->update($table);
                $update->set(['checked' => (int)$checked])->where([
                    self::PK        => $this->id,
                    Activity::PK    => $aid
                ]);
                $this->zdb->execute($update);
                ++$counts['updated'];
            }
        }

        foreach (array_keys($stored) as $aid) {
            if (!isset($this->activities[$aid])) {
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
     * Get event id
     */
    public function getEventId(): ?int
    {
        return $this->event;
    }

    /**
     * Get event
     */
    public function getEvent(): ?Event
    {
        if ($this->event === null) {
            return null;
        }
        if ($this->event_entity?->getId() !== $this->event) {
            $this->event_entity = $this->factory->make(Event::class, ['args' => $this->event]);
        }
        return $this->event_entity;
    }

    /**
     * Get member id
     */
    public function getMemberId(): ?int
    {
        return $this->member;
    }

    /**
     * Get member, empty if booking has no member yet
     */
    public function getMember(): Adherent
    {
        if ($this->member_entity === null || $this->member_entity->id !== $this->member) {
            $this->member_entity = $this->factory->make(Adherent::class, ['args' => $this->member]);
        }
        return $this->member_entity;
    }

    /**
     * Get booking date, as Y-m-d
     */
    public function getDate(): string
    {
        return $this->date;
    }

    /**
     * Is booking paid?
     */
    public function isPaid(): bool
    {
        return $this->paid;
    }

    /**
     * Check posted amount
     *
     * @param string $amount Posted amount
     */
    private function checkAmount(string $amount): void
    {
        //accept comma as decimal separator
        $amount = strtr(trim($amount), ',', '.');
        if ($amount === '') {
            $this->amount = null;
            return;
        }
        if (!is_numeric($amount)) {
            $this->errors[] = _T('Amount must be a number.', 'events');
            return;
        }

        $this->amount = (float)$amount;
        $error = $this->currency->checkDecimals($this->amount, $this->stored_amount, $this->getProposedAmount());
        if ($error !== null) {
            $this->errors[] = $error;
        }
    }

    /**
     * Get amount
     */
    public function getAmount(): ?float
    {
        return $this->amount;
    }

    /**
     * Get payment method
     */
    public function getPaymentMethod(): int
    {
        return $this->payment_method;
    }

    /**
     * Get payment method name
     *
     * @param bool $translated Translated name (default) or original one
     */
    public function getPaymentMethodName(bool $translated = true): string
    {
        //payment method may be missing: 0 is the column default, and types can be removed
        $select = $this->zdb->select(PaymentType::TABLE);
        $select->where([PaymentType::PK => $this->payment_method]);
        if ($this->zdb->execute($select)->count() === 0) {
            return '';
        }
        $pt = new PaymentType($this->zdb, $this->payment_method);
        return $pt->getName(translated: $translated);
    }

    /**
     * Get bank name
     */
    public function getBankName(): ?string
    {
        return $this->bank_name;
    }

    /**
     * Get check number
     */
    public function getCheckNumber(): ?string
    {
        return $this->check_number;
    }

    /**
     * Get number of persons
     */
    public function getNumberPeople(): int
    {
        return $this->number_people;
    }

    /**
     * Get creation date, as Y-m-d
     */
    public function getCreationDate(): string
    {
        return $this->creation_date ?? '';
    }

    /**
     * Set event
     *
     * @param int $event Event id
     */
    public function setEvent(int $event): self
    {
        $this->event = $event;
        return $this;
    }

    /**
     * Set event from an already loaded one
     *
     * @param Event $event Event
     */
    public function useEvent(Event $event): self
    {
        $this->event = $event->getId();
        $this->event_entity = $event;
        return $this;
    }

    /**
     * Set member
     *
     * @param int $member Member id
     */
    public function setMember(int $member): self
    {
        $this->member = $member;
        return $this;
    }

    /**
     * Get comment
     */
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * Has Activity
     *
     * @param int $activity Activity
     */
    public function has(int $activity): bool
    {
        return isset($this->activities[$activity]) && $this->activities[$activity]['checked'];
    }

    /**
     * Load linked activities
     */
    public function loadActivities(): void
    {
        $this->activities = [];
        $select = $this->zdb->select(EVENTS_PREFIX . 'activitiesbookings', 'acb');
        //activities are loaded along with their links
        $select->join(
            ['ac' => PREFIX_DB . EVENTS_PREFIX . Activity::TABLE],
            'acb.' . Activity::PK . ' = ac.' . Activity::PK,
            ['name', 'is_active', 'creation_date', 'comment']
        );
        $select->where(['acb.' . self::PK => $this->id]);
        $results = $this->zdb->execute($select);
        foreach ($results as $result) {
            $this->activities[$result[Activity::PK]] = [
                'activity'  => $this->factory->make(Activity::class, ['args' => $result]),
                'checked'    => $result['checked']
            ];
        }
    }

    /**
     * Get activities
     *
     * @return array<int, array<string,mixed>>
     */
    public function getActivities(): array
    {
        return $this->activities;
    }

    /**
     * Get names of checked activities
     *
     * @return list<string>
     */
    public function getCheckedActivities(): array
    {
        $names = [];
        foreach ($this->activities as $entry) {
            if ($entry['checked']) {
                $names[] = $entry['activity']->getName();
            }
        }
        return $names;
    }

    /**
     * Can current logged-in user book an event
     *
     * Members managing bookings of every group can book any event, others
     * open events that are public or restricted to one of their groups.
     *
     * @param Event $event Event
     */
    public function canBook(Event $event): bool
    {
        if ($this->getGroupScope('events:bookings', $this->login) === null) {
            return true;
        }

        return $event->isOpen() && Events::isVisible($event->getGroup(), Viewer::fromLogin($this->login, $this->zdb));
    }

    /**
     * Can current logged-in user edit booking
     *
     * Staff members can edit any booking, members their own ones, and group
     * managers the ones on events of the groups they manage.
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        if (!$this->isGranted('events:bookings', $login)) {
            return false;
        }
        //granted as the owner only: booking can still be changed
        return $this->accessControl->can(
            permission: 'events:bookings',
            subject: $this->getEvent(),
            login: $login
        ) || $this->isChangeable();
    }

    /**
     * Can login cancel the booking: members cancel their own ones, as long as they can change them
     *
     * @param Login $login Login instance
     */
    public function canCancel(Login $login): bool
    {
        return $this->id !== null
            && $login->id !== null
            && $this->member === $login->id
            && $this->isChangeable();
    }

    /**
     * Can a member change or cancel the booking: event is open, and booking has not been paid
     */
    private function isChangeable(): bool
    {
        return !$this->paid && $this->getEvent()?->isOpen() === true;
    }

    /**
     * Cancel the booking, unless it has been paid, or given to another member, in the meantime
     *
     * @return bool False when booking has not been cancelled
     */
    public function cancel(): bool
    {
        $delete = $this->zdb->delete($this->getTableName());
        $delete->where([self::PK => $this->id, Adherent::PK => $this->member, 'is_paid' => 0]);
        if ($this->zdb->execute($delete)->count() === 0) {
            return false;
        }
        $this->history->add(
            _T("Booking cancelled", "events"),
            $this->getMember()->sfullname . ' - ' . $this->getEvent()?->getName()
        );
        return true;
    }

    /**
     * Get the member the booking belongs to
     */
    public function getOwnerId(): ?int
    {
        return $this->getMemberId();
    }

    /**
     * Get identifiers of the groups the booking belongs to: the one of its event
     *
     * @return array<int>
     */
    public function getGroupsIds(): array
    {
        $group = $this->getEvent()?->getGroup();
        return $group !== null ? [$group] : [];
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
     * Get row class related to current fee status
     *
     * @param bool $public we want the class for public pages
     *
     * @return string the class to apply
     */
    public function getRowClass(bool $public = false): string
    {
        $strclass = 'event-'
            . ($this->isPaid() ? 'paid' : 'notpaid');
        return $strclass;
    }
}
