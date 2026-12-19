<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\IO;

use Collator;
use Galette\IO\PdfAttendanceSheet;
use GaletteEvents\Booking;
use GaletteEvents\Event;

/**
 * Attendance sheet of booked members, with their attendees and activities
 *
 * Each event begins on a new page.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfBookingsSheet extends PdfAttendanceSheet
{
    /** @var array<int, string> Events titles, by the number of their first page */
    private array $events_pages = [];

    /**
     * Draws page header: the event title, repeated on each page but its first one
     *
     * @param int $page  Page number, starting at 1
     * @param int $total Total pages
     */
    protected function drawPageHeader(int $page, int $total): void
    {
        if (isset($this->events_pages[$page])) {
            return;
        }

        $title = '';
        foreach ($this->events_pages as $first => $event_title) {
            if ($first < $page) {
                $title = $event_title;
            }
        }
        $this->setFont('', self::SHEET_FONT);
        $this->text(
            text: $this->doc_title . ' - ' . $title,
            h: 10,
            align: 'C',
            valign: 'C',
            x: $this->getLeft(),
            y: 5
        );
    }

    /**
     * Draw sheets, one for each event of the bookings
     *
     * @param array<Booking> $bookings Bookings
     */
    public function drawBookings(array $bookings): void
    {
        foreach ($this->sortBookings($bookings) as $index => $event_bookings) {
            if ($index > 0) {
                $this->newPage();
            }
            /** @var Event $event */
            $event = $event_bookings[0]->getEvent();
            $this->events_pages[$this->getNumPages()] = $event->getName() . ' - ' . $event->getPeriod();

            $this->PageHeader($this->doc_title);
            $this->setFont('B', self::SHEET_FONT + 4);
            $this->text(text: $event->getName(), h: 8, align: 'C');
            $this->setFont('', self::SHEET_FONT);
            $this->text(text: $event->getPeriod(), h: 7, align: 'C');
            $this->drawEventTable($event_bookings);
        }
    }

    /**
     * Group bookings by event, in chronological order, and sort them by member name
     *
     * @param array<Booking> $bookings Bookings
     *
     * @return list<non-empty-list<Booking>>
     */
    public function sortBookings(array $bookings): array
    {
        $collator = new Collator($this->i18n->getLongID());
        usort(
            $bookings,
            fn(Booking $a, Booking $b): int
                => [$a->getEvent()?->getBeginDate(), $a->getEventId()] <=> [$b->getEvent()?->getBeginDate(), $b->getEventId()]
                ?: (int)$collator->compare($a->getMember()->sname, $b->getMember()->sname)
        );

        $events = [];
        foreach ($bookings as $booking) {
            $events[(int)$booking->getEventId()][] = $booking;
        }
        return array_values($events);
    }

    /**
     * Draw the table of an event
     *
     * @param array<Booking> $bookings Bookings of the event
     */
    private function drawEventTable(array $bookings): void
    {
        $align = $this->i18n->isRTL() ? 'right' : 'left';

        $rows = [];
        $people = 0;
        foreach (array_values($bookings) as $index => $booking) {
            $people += $booking->getNumberPeople();
            $rows[] = [
                '<td style="height:12mm;text-align:right;">' . ($index + 1) . '</td>',
                '<td style="text-align:' . $align . ';">' . self::escape($booking->getMember()->sname) . '</td>',
                '<td style="text-align:center;">' . $booking->getNumberPeople() . '</td>',
                '<td style="text-align:' . $align . ';">' . self::escape(implode(', ', $booking->getCheckedActivities())) . '</td>',
                '<td></td>'
            ];
        }

        $this->writeHTML($this->getHTMLTable(
            widths: ['6%', '31%', '15%', '22%', '26%'],
            headers: [
                '<th></th>',
                '<th>' . self::escape(_T("Name")) . '</th>',
                '<th>' . self::escape(_T("Attendees", "events")) . '</th>',
                '<th>' . self::escape(_T("Activities", "events")) . '</th>',
                '<th>' . self::escape(_T("Signature")) . '</th>'
            ],
            rows: $rows,
            border_color: '#a0a0a0',
            row_attrs: 'nobr="true"'
        ));
        $this->text(text: _T("Attendees:", "events") . ' ' . $people, h: 8, align: $align === 'right' ? 'L' : 'R');
    }
}
