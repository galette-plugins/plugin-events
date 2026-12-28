<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Api\tests\units;

use Safe\DateTimeImmutable;
use Galette\Entity\PaymentType;
use Galette\Core\Preferences;
use Galette\Tests\GaletteApiTestCase;
use GaletteEvents\Booking;
use GaletteEvents\tests\EventsFixtures;

/**
 * Bookings endpoint tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Bookings extends GaletteApiTestCase
{
    use EventsFixtures;

    private const string PATH = '/plugins/events/bookings';

    protected int $seed = 20261228180000;
    protected bool $load_plugins = true;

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
     * Get a date from today
     *
     * @param string $modifier Such as "+3 days"
     */
    private function day(string $modifier): string
    {
        return (new DateTimeImmutable($modifier))->format('Y-m-d');
    }

    /**
     * Members get their own bookings, and only them
     */
    public function testOwnBookings(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        //the application has preferences of its own
        $this->api_container->get(Preferences::class)->pref_currency = 'EUR';
        $day = $this->day('+3 days');
        $later = $this->day('+8 days');

        $dinner = $this->insertEvent(
            'Dinner',
            ['begin_date' => $day, 'end_date' => $day, 'begin_time' => '19:00:00', 'end_time' => '23:00:00']
        );
        $trip = $this->insertEvent('Trip', ['begin_date' => $later, 'end_date' => $later]);
        $meat = $this->insertActivity('Meat');
        $fish = $this->insertActivity('Fish');
        $this->linkActivity($dinner, $meat);
        $this->linkActivity($dinner, $fish);

        $paid = $this->insertBooking(
            $dinner,
            (int)$one->id,
            [
                'number_people' => 2,
                'payment_amount' => 25,
                'payment_method' => PaymentType::CASH,
                'is_paid' => $this->zdb->isPostgres() ? 'true' : 1,
                'booking_date' => $this->day('-2 days')
            ]
        );
        foreach ([$meat => true, $fish => false] as $activity => $checked) {
            $this->zdb->execute(
                $this->zdb->insert(EVENTS_PREFIX . 'activitiesbookings')->values([
                    Booking::PK => $paid,
                    \GaletteEvents\Activity::PK => $activity,
                    'checked' => $this->zdb->isPostgres() ? ($checked ? 'true' : 'false') : (int)$checked
                ])
            );
        }
        //as bookings are stored when no amount is known
        $pending = $this->insertBooking($trip, (int)$one->id, ['payment_amount' => null]);
        $this->insertBooking($dinner, (int)$two->id, ['number_people' => 5]);

        $body = $this->decode($this->apiRequest(self::PATH, $this->createToken((int)$one->id)));
        $this->assertSame(['total' => 2, 'page' => 1, 'per_page' => 20], $body['meta']);
        $this->assertCount(2, $body['data']);
        //last events first
        $this->assertSame(
            [
                'id' => $pending,
                'event' => ['id' => $trip, 'name' => 'Trip', 'all_day' => true, 'begin' => $later, 'end' => $later],
                'booking_date' => $this->day('now'),
                'people_count' => 1,
                'paid' => false,
                'amount' => null,
                'currency' => 'EUR',
                'payment_type' => null,
                'activities' => []
            ],
            $body['data'][0]
        );
        $this->assertSame(
            [
                'id' => $paid,
                'event' => [
                    'id' => $dinner,
                    'name' => 'Dinner',
                    'all_day' => false,
                    'begin' => (new DateTimeImmutable($day . ' 19:00'))->format(DATE_ATOM),
                    'end' => (new DateTimeImmutable($day . ' 23:00'))->format(DATE_ATOM)
                ],
                'booking_date' => $this->day('-2 days'),
                'people_count' => 2,
                'paid' => true,
                'amount' => 25,
                'currency' => 'EUR',
                'payment_type' => ['id' => PaymentType::CASH, 'label' => 'Cash', 'translated_label' => 'Cash'],
                'activities' => [['id' => $meat, 'name' => 'Meat']]
            ],
            $body['data'][1]
        );

        $body = $this->decode($this->apiRequest(self::PATH, $this->createToken((int)$two->id)));
        $this->assertSame(1, $body['meta']['total']);
        $this->assertSame([5], array_column($body['data'], 'people_count'));

        //those who manage bookings get their own ones as well, here none
        $staff = $this->getStaffMember($two);
        $this->zdb->execute($this->zdb->delete(EVENTS_PREFIX . Booking::TABLE)->where(['id_adh' => (int)$two->id]));
        $body = $this->decode($this->apiRequest(self::PATH, $this->createToken((int)$staff->id)));
        $this->assertSame([], $body['data']);
        $this->assertSame(0, $body['meta']['total']);
    }

    /**
     * Bookings are listed by pages
     */
    public function testPagination(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        foreach ([1, 2, 3] as $day) {
            $date = $this->day('+' . $day . ' days');
            $this->insertBooking($this->insertEvent('Day ' . $day, ['begin_date' => $date, 'end_date' => $date]), (int)$one->id);
        }
        $token = $this->createToken((int)$one->id);

        $names = function (array $query) use ($token): array {
            $body = $this->decode($this->apiRequest(self::PATH, $token, query: $query));
            $this->assertSame(3, $body['meta']['total']);
            return array_map(static fn(array $booking): string => $booking['event']['name'], $body['data']);
        };
        $this->assertSame(['Day 3', 'Day 2', 'Day 1'], $names([]));
        $this->assertSame(['Day 3', 'Day 2'], $names(['per_page' => '2']));
        $this->assertSame(['Day 1'], $names(['per_page' => '2', 'page' => '2']));
        $this->assertSame([], $names(['per_page' => '2', 'page' => '3']));

        $this->assertProblem($this->apiRequest(self::PATH, $token, query: ['per_page' => '0']), 400);
    }

    /**
     * Bookings need a token, and the API to be enabled
     */
    public function testAccess(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $this->assertProblem($this->apiRequest(self::PATH), 401);
        $this->assertSame(200, $this->apiRequest(self::PATH, $token)->getStatusCode());

        $this->setApiEnabled(enabled: false);
        $this->assertProblem($this->apiRequest(self::PATH, $token), 403);
    }
}
