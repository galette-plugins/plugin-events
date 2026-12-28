<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Api;

use Galette\Util\Currency;
use GaletteEvents\Booking;
use LogicException;

/**
 * Bookings, as the REST API sends them to the member who has booked
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class BookingNormalizer
{
    /** @var array<int, ?array{id: int, label: string}> Payment types, by identifier */
    private array $payment_types = [];

    /**
     * Constructor
     *
     * @param EventNormalizer $events   Events normalizer, for the booked event
     * @param Currency        $currency Currency of the instance
     */
    public function __construct(
        private readonly EventNormalizer $events,
        private readonly Currency $currency
    ) {
    }

    /**
     * Normalize a booking
     *
     * @param Booking $booking Booking
     *
     * @return array<string, mixed>
     */
    public function normalize(Booking $booking): array
    {
        $event = $booking->getEvent();
        if ($event === null) {
            throw new LogicException('Booking #' . $booking->getId() . ' has no event.');
        }

        $activities = [];
        foreach ($booking->getActivities() as $id => $entry) {
            if ($entry['checked']) {
                $activities[] = ['id' => (int)$id, 'name' => (string)$entry['activity']->getName()];
            }
        }

        return [
            'id' => $booking->getId(),
            'event' => $this->events->summarize($event),
            'booking_date' => $booking->getDate(),
            'people_count' => $booking->getNumberPeople(),
            'paid' => $booking->isPaid(),
            'amount' => EventNormalizer::amount($booking->getAmount()),
            //the one of the instance, null when it is not set
            'currency' => $this->currency->getCode(),
            //until a booking is paid, its payment type is only the default one
            'payment_type' => $booking->isPaid() ? $this->getPaymentType($booking) : null,
            'activities' => $activities
        ];
    }

    /**
     * Get the payment type of a booking, if it still exists
     *
     * @param Booking $booking Booking
     *
     * @return ?array{id: int, label: string}
     */
    private function getPaymentType(Booking $booking): ?array
    {
        $id = $booking->getPaymentMethod();
        if (!array_key_exists($id, $this->payment_types)) {
            //original label: the API adds the translated one
            $label = $booking->getPaymentMethodName(translated: false);
            $this->payment_types[$id] = $label === '' ? null : ['id' => $id, 'label' => $label];
        }
        return $this->payment_types[$id];
    }
}
