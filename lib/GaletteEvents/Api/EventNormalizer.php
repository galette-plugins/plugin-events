<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Api;

use Safe\DateTimeImmutable;
use Galette\Core\ObjectFactory;
use Galette\Entity\Group;
use Galette\Util\Currency;
use GaletteEvents\Activity;
use GaletteEvents\Event;

/**
 * Events, as the REST API sends them
 *
 * Only what members see on the event page: numbers of attendees and of
 * payments, shown to those who manage bookings, are left out.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EventNormalizer
{
    /** @var array<int, ?string> Groups full names, by identifier */
    private array $groups = [];

    /**
     * Constructor
     *
     * @param ObjectFactory $factory  Objects factory
     * @param Currency      $currency Currency of the instance
     */
    public function __construct(
        private readonly ObjectFactory $factory,
        private readonly Currency $currency
    ) {
    }

    /**
     * Normalize an event
     *
     * @param Event                                                                         $event      Event
     * @param int                                                                           $people     Number of booked places
     * @param ?array{id: int, date: string, number_people: int, paid: bool, amount: ?float} $booking    What the member the event is sent to has booked, if anything
     * @param bool                                                                          $activities With offered activities, as on the event page
     *
     * @return array<string, mixed>
     */
    public function normalize(Event $event, int $people, ?array $booking, bool $activities = false): array
    {
        $capacity = $event->getCapacity();
        $price = $event->getPrice();
        $group = $event->getGroup();

        $data = [
            ...$this->summarize($event),
            'summary' => self::text($event->getSummary()),
            //plain text, as it is typed
            'description' => self::text($event->getComment()),
            'address' => $this->getAddress($event),
            'group' => $group === null ? null : ['id' => $group, 'name' => $this->getGroupName($group)],
            //whether bookings are still taken, whatever the places left
            'open' => $event->isOpen(),
            'public' => $event->isPublic(),
            'capacity' => $capacity,
            'places_left' => $capacity === null ? null : max(0, $capacity - $people),
            'booking_deadline_date' => $event->getBookingDeadline(),
            'price' => $price === null ? null : round($price, 2),
            //the one of the instance, null when it is not set
            'currency' => $this->currency->getCode(),
            'booking' => $booking === null ? null : [
                'id' => $booking['id'],
                'booking_date' => $booking['date'],
                'people_count' => $booking['number_people'],
                'paid' => $booking['paid'],
                'amount' => self::amount($booking['amount'])
            ]
        ];

        if ($activities) {
            $data['activities'] = [];
            foreach ($event->getOfferedActivities() as $id => $entry) {
                $data['activities'][] = [
                    'id' => (int)$id,
                    'name' => (string)$entry['activity']->getName(),
                    'required' => (int)$entry['status'] === Activity::REQUIRED,
                    'price' => self::amount($entry['price'])
                ];
            }
        }

        return $data;
    }

    /**
     * Normalize what tells which event it is, and when
     *
     * An event that lasts all day has dates; another one begins at a date
     * and time. Its end is one as well when it is known, the date of its
     * last day when it lasts several days, and nothing otherwise.
     *
     * @param Event $event Event
     *
     * @return array{id: ?int, name: string, all_day: bool, begin: string, end: ?string}
     */
    public function summarize(Event $event): array
    {
        $begin_time = $event->getBeginTime();
        $end_time = $event->getEndTime();
        if ($begin_time === null) {
            $begin = $event->getBeginDate();
            $end = $event->getEndDate();
        } else {
            $begin = self::dateTime($event->getBeginDate(), $begin_time);
            $end = $event->getEndDate() !== $event->getBeginDate() ? $event->getEndDate() : null;
            if ($end_time !== null) {
                $end = self::dateTime($event->getEndDate(), $end_time);
            }
        }

        return [
            'id' => $event->getId(),
            'name' => $event->getName(),
            'all_day' => $begin_time === null,
            'begin' => $begin,
            'end' => $end
        ];
    }

    /**
     * Get the address of an event, named as members ones are in the API
     *
     * @param Event $event Event
     *
     * @return array{formatted: ?string, street_address: ?string, locality: ?string, postal_code: ?string, country: ?string}
     */
    private function getAddress(Event $event): array
    {
        $street = self::text($event->getAddress());
        $locality = self::text($event->getTown());
        $postal_code = self::text($event->getZip());
        $country = self::text($event->getCountry() ?? '');

        return [
            'formatted' => self::text(
                implode(
                    "\n",
                    array_filter(
                        [(string)$street, trim($postal_code . ' ' . $locality), (string)$country],
                        static fn(string $line): bool => $line !== ''
                    )
                )
            ),
            'street_address' => $street,
            'locality' => $locality,
            'postal_code' => $postal_code,
            'country' => $country
        ];
    }

    /**
     * Get the full name of a group
     *
     * @param int $id Group identifier
     */
    private function getGroupName(int $id): ?string
    {
        if (!array_key_exists($id, $this->groups)) {
            $this->groups[$id] = $this->factory->make(Group::class, ['args' => $id])->getFullName();
        }
        return $this->groups[$id];
    }

    /**
     * Write a date and a time with their offset: clients may be in another time zone
     *
     * Times are stored without zone, they are the ones of the server.
     *
     * @param string $date Date, as Y-m-d
     * @param string $time Time, as H:i
     */
    private static function dateTime(string $date, string $time): string
    {
        return (new DateTimeImmutable($date . ' ' . $time))->format(DATE_ATOM);
    }

    /**
     * Get a text, or null when there is none
     *
     * @param string $text Text
     */
    private static function text(string $text): ?string
    {
        $text = trim($text);
        return $text === '' ? null : $text;
    }

    /**
     * Get an amount as it is stored
     *
     * @param ?float $amount Amount
     */
    public static function amount(?float $amount): ?float
    {
        return $amount === null ? null : round($amount, 2);
    }
}
