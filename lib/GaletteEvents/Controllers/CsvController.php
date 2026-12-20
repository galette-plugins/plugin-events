<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers;

use Galette\Controllers\Attributes\Route;
use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Core\PluginControllerTrait;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\IO\Csv;
use Galette\IO\CsvOut;
use GaletteEvents\Booking;
use GaletteEvents\Event;
use GaletteEvents\Filters\BookingsList;
use GaletteEvents\NotFoundException;
use GaletteEvents\Repository\Bookings;

/**
 * CSV controller for events plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvController extends \Galette\Controllers\CsvController
{
    use PluginControllerTrait;

    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Events")]
    protected array $module_info;

    /**
     * Bookings CSV exports
     *
     * @param ?int $id Event ID, if any
     */
    #[Route(
        name: 'event_bookings_export',
        pattern: '/events/{id:\d+}/export/bookings',
        methods: ['GET', 'POST']
    )]
    #[Route(
        name: 'events_bookings_export',
        pattern: '/events/export/bookings',
        methods: 'POST'
    )]
    public function bookingsExport(Request $request, Response $response, ?int $id = null): Response
    {
        if (!$this->accessControl->can('member:export')) {
            Analog::log(
                'Logged in member ' . $this->login->login
                . ' has tried to export bookings without the right to do so.',
                Analog::WARNING
            );
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('events_bookings', ['event' => 'all'])
            );
        }

        $post = $request->getParsedBody();
        $get = $request->getQueryParams();
        $csv = new CsvOut();

        //filters come from bookings list, or from its batch actions
        $session_var = $post['session_var'] ?? $get['session_var'] ?? $this->getFilterName('bookings');
        if (!in_array($session_var, [$this->getFilterName('bookings'), 'plugin-events-bookings'], strict: true)) {
            $session_var = $this->getFilterName('bookings');
        }
        if ($id === null && ($this->session->$session_var ?? null) instanceof BookingsList) {
            $filters = $this->session->$session_var;
        } else {
            $filters = new BookingsList($this->preferences);
        }

        if ($id !== null) {
            $filters->event_filter = $id;
        }

        $bookings = $this->factory->make(Bookings::class, ['filters' => $filters]);
        $bookings_list = $bookings->getList(full: true);

        $labels = [
            _T('Event', 'events'),
            _T('Name'),
            _T('First name'),
            _T('Address'),
            _T('Zip code', 'events'),
            _T('City'),
            _T('Phone'),
            _T('GSM'),
            _T('Email'),
            _T('Group'),
            _T('Number of persons', 'events'),
        ];

        //activities are only available for one event
        $event = null;
        if ($filters->event_filter !== null) {
            try {
                $event = $this->factory->make(Event::class, ['args' => $filters->event_filter]);
            } catch (NotFoundException) {
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [sprintf(
                        //TRANS: %1$s is the event identifier
                        _T('No event #%1$s.', 'events'),
                        $filters->event_filter
                    )],
                    redirect_url: $this->routeparser->urlFor('events_bookings', ['event' => 'all'])
                );
            }
            $activities = $event->getActivities();
            foreach ($activities as $activity) {
                $labels[] = $activity['activity']->getName();
            }
        }

        $labels = array_merge(
            $labels,
            [
                _T('Amount', 'events'),
                _T('Payment type'),
                _T('Bank name', 'events'),
                //TRANS: Bank check number
                _T('Check number', 'events'),
                _T('Paid', 'events'),
                _T('Booking date', 'events'),
                _T('Comment', 'events'),
            ]
        );

        //prepare labels to work with external soft: requires no accent and MAJ
        foreach ($labels as &$label) {
            $string = htmlentities($label, ENT_NOQUOTES, 'utf-8');
            $string = preg_replace(
                '#&([A-za-z])(?:acute|cedil|caron|circ|grave|orn|ring|slash|th|tilde|uml);#',
                '\1',
                $string
            );
            $string = preg_replace('#&([A-za-z]{2})(?:lig);#', '\1', $string);
            $string = preg_replace('#&[^;]+;#', '', $string);
            $label = strtoupper($string);
        }

        $list = [];
        foreach ($bookings_list as $booking) {
            $member = $booking->getMember();
            $entry = [
                $booking->getEvent()->getName(),
                $member->name,
                $member->surname,
                $member->address,
                $member->zipcode,
                $member->town,
                $member->phone,
                $member->gsm,
                $member->email,
                $booking->getEvent()->getGroupName(),
                $booking->getNumberPeople()
            ];

            if ($event !== null) {
                $bactivities = $booking->getActivities();
                foreach (array_keys($activities) as $aid) {
                    $entry[] = isset($bactivities[$aid]) && $bactivities[$aid]['checked'] ? _T('Yes') : _T('No');
                }
            }

            $list[] = array_merge($entry, $this->getPaymentDetails($booking));
        }

        //TRANS: this is a filename: all lowercase, no special character, no space.
        $filename = _T('bookingslist', 'events') . '.csv';
        $filepath = CsvOut::DEFAULT_DIRECTORY . $filename;
        $fp = fopen($filepath, 'w');
        if ($fp) {
            $csv->export(
                rs: $list,
                separator: Csv::DEFAULT_SEPARATOR,
                quote: Csv::DEFAULT_QUOTE,
                titles: $labels,
                file: $fp
            );
            fclose($fp);
            $written[] = [
                'name' => $filename,
                'file' => $filepath
            ];
        }

        return $this->sendResponse(
            request: $request,
            response: $response,
            filepath: $filepath,
            filename: $filename
        );
    }

    /**
     * Get last columns of a booking: its payment, date and comment
     *
     * @param Booking $booking Booking
     *
     * @return list<string|float|null>
     */
    private function getPaymentDetails(Booking $booking): array
    {
        return [
            $booking->getAmount(),
            $booking->getPaymentMethodName(),
            $booking->getBankName(),
            $booking->getCheckNumber(),
            $booking->isPaid() ? _T('Yes') : _T('No'),
            $booking->getDate(),
            $booking->getComment()
        ];
    }
}
