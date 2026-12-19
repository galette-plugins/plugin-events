<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Core\PluginControllerTrait;
use GaletteEvents\Booking;
use GaletteEvents\Event;
use GaletteEvents\Filters\BookingsList;
use GaletteEvents\IO\PdfBookingsSheet;
use GaletteEvents\NotFoundException;
use GaletteEvents\Repository\Bookings;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * PDF controller for events plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfController extends \Galette\Controllers\PdfController
{
    use PluginControllerTrait;

    /** Session key of the bookings selected for an attendance sheet */
    public const string SESSION_VAR = 'plugin-events-attendance';

    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Events")]
    protected array $module_info;

    /**
     * Attendance sheet of an event
     *
     * @param int $id Event ID
     */
    #[Route(
        name: 'events_event_attendance',
        pattern: '/event/{id:\d+}/attendance'
    )]
    public function eventAttendance(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [sprintf(
                    //TRANS: %1$s is the event identifier
                    _T('No event #%1$s.', 'events'),
                    $id
                )],
                redirect_url: $this->routeparser->urlFor('events_events')
            );
        }

        if (!$this->accessControl->can('events:bookings', $event)) {
            Analog::log(
                'Logged in member ' . $this->login->login
                . ' has tried to print attendance sheet of event #' . $id . ' without the right to do so.',
                Analog::WARNING
            );
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('events_events')
            );
        }

        $filters = new BookingsList($this->preferences);
        $filters->event_filter = $id;
        return $this->sendSheet($response, $filters, $this->routeparser->urlFor('events_events'));
    }

    /**
     * Attendance sheet of selected bookings
     */
    #[Route(
        name: 'events_bookings_attendance',
        pattern: '/bookings/attendance',
        methods: 'POST'
    )]
    public function bookingsAttendance(Request $request, Response $response): Response
    {
        $list_url = $this->routeparser->urlFor('events_bookings', ['event' => 'guess']);
        $filters = $this->session->{self::SESSION_VAR} ?? null;
        if (!$filters instanceof BookingsList || $filters->selected === []) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No booking was selected, please check at least one.", "events")],
                redirect_url: $list_url
            );
        }
        return $this->sendSheet($response, $filters, $list_url);
    }

    /**
     * Send the attendance sheet of filtered bookings
     *
     * @param BookingsList $filters      Bookings filters
     * @param string       $redirect_url Where to go when there is no booking
     */
    private function sendSheet(Response $response, BookingsList $filters, string $redirect_url): Response
    {
        //restricted to bookings current logged-in user can list
        $list = $this->factory->make(Bookings::class, ['filters' => $filters])->getList(full: true);
        //members have their own bookings in their list: they are printed by those who manage them only
        $list = array_filter(
            $list,
            fn(Booking $booking): bool => $this->accessControl->can('events:bookings', $booking->getEvent())
        );
        if (count($list) === 0) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No booking has been found", "events")],
                redirect_url: $redirect_url
            );
        }

        $pdf = $this->factory->make(PdfBookingsSheet::class);
        $pdf->drawBookings($list);
        return $this->sendResponse($response, $pdf);
    }
}
