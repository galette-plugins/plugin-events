<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette Events',     //Name
    desc: 'Events management',  //Short description
    author: 'Johan Cwiklinski', //Author
    version: '2.3.1',           //Version
    compver: '1.4.0',           //Galette compatible version
    route: 'events',            //routing name and translation domain
    date: '2026-11-10',         //Release date
    acls: [                     //Permissions needed
        'events_events'             => 'member',
        'events_event_show'         => 'member',
        'events_event_ics'          => 'member',
        'events_bookings'           => 'member',
        'filter-eventslist'         => 'member',
        'events_event_add'          => 'events:edit',
        'events_event_edit'         => 'events:edit',
        'events_event_duplicate'    => 'events:edit',
        'events_storeevent_add'     => 'events:edit',
        'events_storeevent_edit'    => 'events:edit',
        //exact names: Galette catches every route containing "remove" in a regular expression
        'events_remove_event'       => 'events:remove',
        'events_do_remove_event'    => 'events:remove',
        'events_booking_add'        => 'member',
        'events_booking_edit'       => 'member',
        'events_storebooking_add'   => 'member',
        'events_storebooking_edit'  => 'member',
        'events_my_bookings'        => 'member',
        'events_cancel_booking'     => 'member',
        'events_do_cancel_booking'  => 'member',
        'ajax-events_booking_activities' => 'member',
        'ajax-events_booking_amount' => 'member',
        'events_remove_booking'     => 'events:booking-remove',
        'events_do_remove_booking'  => 'events:booking-remove',
        'filter-bookingslist'       => 'member',
        'batch-eventslist'          => 'mailing:send|member:export|member:print|events:payments',
        'events_bookings_payment'   => 'events:payments',
        'events_do_bookings_payment' => 'events:payments',
        'events_preferences'        => 'admin',
        'events_store_preferences'  => 'admin',
        'events_activities'         => 'events:activities',
        'filter-activitieslist'     => 'events:activities',
        'events_activity_add'       => 'events:activities',
        'events_activity_edit'      => 'events:activities',
        'events_activity_attach'    => 'events:activities',
        'events_do_activity_attach' => 'events:activities',
        'events_storeactivity_add'  => 'events:activities',
        'events_storeactivity_edit' => 'events:activities',
        'events_remove_activity'    => 'events:activities',
        'events_do_remove_activity' => 'events:activities',
        'events_event_attendance'   => 'member:print',
        'events_bookings_attendance' => 'member:print',
        'event_bookings_export'     => 'member:export',
        'events_bookings_export'    => 'member:export',
        'events_calendar'           => 'member',
        'events_feed_subscribe'     => 'member',
        'events_feed_regenerate'    => 'member',
        'ajax-events_calendar'      => 'member'
    ],
    dbver: 1.3
);
