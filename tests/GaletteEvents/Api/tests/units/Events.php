<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Api\tests\units;

use Safe\DateTimeImmutable;
use Galette\Core\Preferences;
use Galette\Tests\GaletteApiTestCase;
use GaletteEvents\Activity;
use GaletteEvents\PluginGaletteEvents;
use GaletteEvents\tests\EventsFixtures;

/**
 * Events endpoints tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Events extends GaletteApiTestCase
{
    use EventsFixtures;

    private const string PATH = '/plugins/events/events';

    protected int $seed = 20261228170000;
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
     * Names of listed events, in their order
     *
     * @param string                $token Token
     * @param array<string, string> $query Query parameters
     *
     * @return list<string>
     */
    private function getNames(string $token, array $query = []): array
    {
        $response = $this->apiRequest(self::PATH, $token, query: $query);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        return array_values(array_map(
            static fn(array $event): string => $event['name'],
            $this->decode($response)['data']
        ));
    }

    /**
     * The plugin is listed with its endpoints, which are all described
     */
    public function testDeclared(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $plugins = array_column($this->decode($this->apiRequest('/plugins', $token))['data'], column_key: null, index_key: 'id');
        $this->assertArrayHasKey('events', $plugins);
        $this->assertSame('Galette Events', $plugins['events']['name']);
        $this->assertSame(PluginGaletteEvents::API_VERSION, $plugins['events']['api']);

        $this->assertPluginDocumented('plugin-events');
    }

    /**
     * Members get the events of the calendar, staff members all of them
     */
    public function testVisibility(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $chess = $this->createGroup('Chess', members: [$one]);
        $managed = $this->createGroup('Managed', managers: [$two]);
        $other = $this->createGroup('Other');

        $ids = [
            'All' => $this->insertEvent('All', ['begin_date' => $this->day('+1 day')]),
            'Chess night' => $this->insertEvent('Chess night', ['begin_date' => $this->day('+2 days'), 'id_group' => $chess->getId()]),
            'Managed meeting' => $this->insertEvent('Managed meeting', ['begin_date' => $this->day('+3 days'), 'id_group' => $managed->getId()]),
            'Other party' => $this->insertEvent('Other party', ['begin_date' => $this->day('+4 days'), 'id_group' => $other->getId()]),
            'Booked' => $this->insertEvent('Booked', ['begin_date' => $this->day('+5 days'), 'id_group' => $other->getId()])
        ];
        $this->insertBooking($ids['Booked'], (int)$one->id);

        $expected = [
            (int)$one->id => ['All', 'Chess night', 'Booked'],
            (int)$two->id => ['All', 'Managed meeting']
        ];
        foreach ($expected as $member => $names) {
            $token = $this->createToken($member);
            $this->assertSame($names, $this->getNames($token));
            foreach ($ids as $name => $id) {
                $response = $this->apiRequest(self::PATH . '/' . $id, $token);
                if (in_array($name, $names, strict: true)) {
                    $this->assertSame(200, $response->getStatusCode(), $name);
                    $this->assertSame($name, $this->decode($response)['data']['name']);
                } else {
                    //as a missing event
                    $problem = $this->assertProblem($response, 404);
                    $this->assertSame('Event not found.', $problem['detail']);
                }
            }
        }

        $token = $this->createToken((int)$this->getStaffMember($two)->id);
        $this->assertSame(array_keys($ids), $this->getNames($token));
        $this->assertSame(200, $this->apiRequest(self::PATH . '/' . $ids['Other party'], $token)->getStatusCode());

        $problem = $this->assertProblem($this->apiRequest(self::PATH . '/999999', $token), 404);
        $this->assertSame('Event not found.', $problem['detail']);
        $this->assertProblem($this->apiRequest(self::PATH . '/99999999999', $token), 404);
    }

    /**
     * Closed and full events are listed, and tell they are
     */
    public function testClosedAndFull(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $ids = [
            'Closed' => $this->insertEvent('Closed', ['begin_date' => $this->day('+1 day'), 'is_open' => false]),
            'Deadline over' => $this->insertEvent(
                'Deadline over',
                ['begin_date' => $this->day('+2 days'), 'booking_deadline' => $this->day('-1 day')]
            ),
            'Full' => $this->insertEvent('Full', ['begin_date' => $this->day('+3 days'), 'capacity' => 3]),
            'Overbooked' => $this->insertEvent('Overbooked', ['begin_date' => $this->day('+4 days'), 'capacity' => 1]),
            'Places left' => $this->insertEvent('Places left', ['begin_date' => $this->day('+5 days'), 'capacity' => 10]),
            'Unlimited' => $this->insertEvent('Unlimited', ['begin_date' => $this->day('+6 days')])
        ];
        $this->insertBooking($ids['Full'], (int)$one->id, ['number_people' => 2]);
        $this->insertBooking($ids['Full'], (int)$two->id);
        $this->insertBooking($ids['Overbooked'], (int)$two->id, ['number_people' => 4]);
        $this->insertBooking($ids['Places left'], (int)$two->id, ['number_people' => 4]);
        $this->insertBooking($ids['Unlimited'], (int)$two->id, ['number_people' => 4]);

        $token = $this->createToken((int)$one->id);
        $events = array_column($this->decode($this->apiRequest(self::PATH, $token))['data'], column_key: null, index_key: 'name');
        $this->assertSame(array_keys($ids), array_keys($events));

        $states = [];
        foreach ($events as $name => $event) {
            $states[$name] = [$event['open'], $event['capacity'], $event['places_left']];
            //same on the event page
            $page = $this->decode($this->apiRequest(self::PATH . '/' . $event['id'], $token))['data'];
            $this->assertSame([], $page['activities']);
            unset($page['activities']);
            $this->assertSame($event, $page, $name);
            //numbers of attendees are for those who manage bookings
            $this->assertArrayNotHasKey('attendees', $event);
            $this->assertArrayNotHasKey('paid_attendees', $event);
        }
        $this->assertSame(
            [
                'Closed' => [false, null, null],
                'Deadline over' => [false, null, null],
                'Full' => [true, 3, 0],
                'Overbooked' => [true, 1, 0],
                'Places left' => [true, 10, 6],
                'Unlimited' => [true, null, null]
            ],
            $states
        );

        //only the booking of the token owner
        $this->assertSame(
            ['id', 'booking_date', 'people_count', 'paid', 'amount'],
            array_keys($events['Full']['booking'])
        );
        $this->assertSame(2, $events['Full']['booking']['people_count']);
        $this->assertNull($events['Overbooked']['booking']);
    }

    /**
     * Upcoming events come closest first, past ones and all of them latest first
     */
    public function testPeriods(): void
    {
        $this->buildApi();
        $this->insertEvent('Past', ['begin_date' => $this->day('-10 days'), 'end_date' => $this->day('-1 day')]);
        $this->insertEvent('Older', ['begin_date' => $this->day('-20 days'), 'end_date' => $this->day('-20 days')]);
        $this->insertEvent('Ongoing', ['begin_date' => $this->day('-2 days'), 'end_date' => $this->day('+2 days')]);
        $this->insertEvent('Today', ['begin_date' => $this->day('now'), 'end_date' => $this->day('now')]);
        $this->insertEvent('Far', ['begin_date' => $this->day('+60 days'), 'end_date' => $this->day('+60 days')]);
        $this->insertEvent('Near', ['begin_date' => $this->day('+6 days'), 'end_date' => $this->day('+6 days')]);

        $token = $this->createToken((int)$this->getMemberOne()->id);
        $this->assertSame(['Ongoing', 'Today', 'Near', 'Far'], $this->getNames($token));
        $this->assertSame(['Ongoing', 'Today', 'Near', 'Far'], $this->getNames($token, ['period' => 'upcoming']));
        $this->assertSame(['Past', 'Older'], $this->getNames($token, ['period' => 'past']));
        $this->assertSame(
            ['Far', 'Near', 'Today', 'Ongoing', 'Past', 'Older'],
            $this->getNames($token, ['period' => 'all'])
        );

        $problem = $this->assertProblem($this->apiRequest(self::PATH, $token, query: ['period' => 'tomorrow']), 400);
        $this->assertSame('period must be one of upcoming, past or all.', $problem['detail']);
    }

    /**
     * Events are listed by pages
     */
    public function testPagination(): void
    {
        $this->buildApi();
        foreach ([1, 2, 3] as $day) {
            $this->insertEvent('Day ' . $day, ['begin_date' => $this->day('+' . $day . ' days')]);
        }
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $body = $this->decode($this->apiRequest(self::PATH, $token));
        $this->assertSame(['total' => 3, 'page' => 1, 'per_page' => 20], $body['meta']);
        $this->assertCount(3, $body['data']);

        $this->assertSame(['Day 1', 'Day 2'], $this->getNames($token, ['per_page' => '2']));
        $this->assertSame(['Day 3'], $this->getNames($token, ['per_page' => '2', 'page' => '2']));
        $body = $this->decode($this->apiRequest(self::PATH, $token, query: ['per_page' => '2', 'page' => '3']));
        $this->assertSame([], $body['data']);
        $this->assertSame(['total' => 3, 'page' => 3, 'per_page' => 2], $body['meta']);

        $this->assertProblem($this->apiRequest(self::PATH, $token, query: ['per_page' => '101']), 400);
        $this->assertProblem($this->apiRequest(self::PATH, $token, query: ['page' => '0']), 400);
    }

    /**
     * What an event tells
     */
    public function testEvent(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $group = $this->createGroup('Chess', members: [$one]);
        $day = $this->day('+3 days');
        $next = $this->day('+4 days');
        $deadline = $this->day('+1 day');
        //the application has preferences of its own
        $this->api_container->get(Preferences::class)->pref_currency = 'EUR';

        $id = $this->insertEvent(
            'Tournament',
            [
                'begin_date' => $day,
                'end_date' => $day,
                'begin_time' => '14:00:00',
                'end_time' => '17:30:00',
                'address' => '1 chess street',
                'zip' => '59000',
                'town' => 'Lille',
                'country' => 'France',
                'id_group' => $group->getId(),
                'summary' => 'Yearly tournament',
                'comment' => "Bring your board.\nLunch <b>is</b> offered.",
                'is_public' => true,
                'capacity' => 20,
                'booking_deadline' => $deadline,
                'price' => 12.5
            ]
        );
        $lunch = $this->insertActivity('Lunch');
        $visit = $this->insertActivity('Visit');
        $removed = $this->insertActivity('No longer offered');
        $this->linkActivity($id, $lunch, Activity::REQUIRED);
        $this->linkActivity($id, $visit);
        $this->linkActivity($id, $removed, Activity::NO);
        $this->zdb->execute(
            $this->zdb->update(EVENTS_PREFIX . 'activitiesevents')
                ->set(['price' => 4])
                ->where([\GaletteEvents\Event::PK => $id, Activity::PK => $visit])
        );
        $booking = $this->insertBooking($id, (int)$one->id, ['number_people' => 3, 'payment_amount' => 37.5]);
        $this->insertBooking($id, (int)$this->getMemberTwo()->id, ['number_people' => 2]);

        $token = $this->createToken((int)$one->id);
        $event = $this->decode($this->apiRequest(self::PATH . '/' . $id, $token))['data'];
        $this->assertSame(
            [
                'id' => $id,
                'name' => 'Tournament',
                'all_day' => false,
                'begin' => (new DateTimeImmutable($day . ' 14:00'))->format(DATE_ATOM),
                'end' => (new DateTimeImmutable($day . ' 17:30'))->format(DATE_ATOM),
                'summary' => 'Yearly tournament',
                //plain text, as it has been typed
                'description' => "Bring your board.\nLunch <b>is</b> offered.",
                'address' => [
                    'formatted' => "1 chess street\n59000 Lille\nFrance",
                    'street_address' => '1 chess street',
                    'locality' => 'Lille',
                    'postal_code' => '59000',
                    'country' => 'France'
                ],
                'group' => ['id' => $group->getId(), 'name' => 'Chess'],
                'open' => true,
                'public' => true,
                'capacity' => 20,
                'places_left' => 15,
                'booking_deadline_date' => $deadline,
                'price' => 12.5,
                'currency' => 'EUR',
                'booking' => [
                    'id' => $booking,
                    'booking_date' => $this->day('now'),
                    'people_count' => 3,
                    'paid' => false,
                    'amount' => 37.5
                ],
                'activities' => [
                    ['id' => $lunch, 'name' => 'Lunch', 'required' => true, 'price' => null],
                    ['id' => $visit, 'name' => 'Visit', 'required' => false, 'price' => 4]
                ]
            ],
            $event
        );
        $this->assertMatchesRegularExpression('/^' . $day . 'T14:00:00[+-]\d{2}:\d{2}$/', $event['begin']);

        //activities are for the event page
        $listed = $this->decode($this->apiRequest(self::PATH, $token))['data'][0];
        unset($event['activities']);
        $this->assertSame($event, $listed);

        //all day events have dates, other ones an end when it is known
        $bare = $this->insertEvent('Bare', ['begin_date' => $day, 'end_date' => $next, 'town' => '']);
        $evening = $this->insertEvent('Evening', ['begin_date' => $day, 'end_date' => $day, 'begin_time' => '19:00:00']);
        $weekend = $this->insertEvent('Weekend', ['begin_date' => $day, 'end_date' => $next, 'begin_time' => '19:00:00']);

        $event = $this->decode($this->apiRequest(self::PATH . '/' . $bare, $token))['data'];
        $this->assertSame([true, $day, $next], [$event['all_day'], $event['begin'], $event['end']]);
        $this->assertSame(
            ['formatted' => null, 'street_address' => null, 'locality' => null, 'postal_code' => null, 'country' => null],
            $event['address']
        );
        foreach (['summary', 'description', 'group', 'capacity', 'places_left', 'booking_deadline_date', 'price', 'booking'] as $property) {
            $this->assertNull($event[$property], $property);
        }
        $this->assertFalse($event['public']);

        $event = $this->decode($this->apiRequest(self::PATH . '/' . $evening, $token))['data'];
        $this->assertSame(
            [false, (new DateTimeImmutable($day . ' 19:00'))->format(DATE_ATOM), null],
            [$event['all_day'], $event['begin'], $event['end']]
        );
        $event = $this->decode($this->apiRequest(self::PATH . '/' . $weekend, $token))['data'];
        $this->assertSame($next, $event['end']);
    }

    /**
     * A page of events costs the same number of queries, whatever the events it lists
     */
    public function testQueries(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $token = $this->createToken((int)$one->id);
        $activity = $this->insertActivity('Lunch');

        $count = function () use ($token): array {
            $counts = [];
            foreach (['events_events', 'events_bookings', 'events_activit'] as $table) {
                $counts[$table] = $this->countQueries(
                    function () use ($token): void {
                        $this->assertSame(200, $this->apiRequest(self::PATH, $token)->getStatusCode());
                    },
                    $table
                );
            }
            return $counts;
        };

        $id = $this->insertEvent('Day 1', ['begin_date' => $this->day('+1 day'), 'capacity' => 5]);
        $this->linkActivity($id, $activity);
        $this->insertBooking($id, (int)$one->id);
        $single = $count();
        $this->assertSame(0, $single['events_activit']);
        $this->assertGreaterThan(0, $single['events_events']);
        $this->assertGreaterThan(0, $single['events_bookings']);

        foreach ([2, 3, 4, 5] as $day) {
            $id = $this->insertEvent('Day ' . $day, ['begin_date' => $this->day('+' . $day . ' days'), 'capacity' => 5]);
            $this->linkActivity($id, $activity);
            $this->insertBooking($id, (int)$one->id);
        }
        $this->assertSame($single, $count());
    }

    /**
     * Events need a token, and the API to be enabled
     */
    public function testAccess(): void
    {
        $this->buildApi();
        $id = $this->insertEvent('All');
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $this->assertProblem($this->apiRequest(self::PATH), 401);
        $this->assertProblem($this->apiRequest(self::PATH . '/' . $id), 401);
        $this->assertSame(200, $this->apiRequest(self::PATH . '/' . $id, $token)->getStatusCode());

        $this->setApiEnabled(enabled: false);
        $this->assertProblem($this->apiRequest(self::PATH, $token), 403);
        $this->assertProblem($this->apiRequest(self::PATH . '/' . $id, $token), 403);
    }
}
