--
-- This file is part of Galette Events plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Maximum number of attendees, and last day to book; none when they are not limited
ALTER TABLE galette_events_events
  ADD COLUMN capacity integer default NULL,
  ADD COLUMN booking_deadline date default NULL;

-- Prices per person, of events and of each of their activities; none when they are not set
ALTER TABLE galette_events_events
  ADD COLUMN price numeric(15,2) default NULL;
ALTER TABLE galette_events_activitiesevents
  ADD COLUMN price numeric(15,2) default NULL;

-- Day the member was reminded of the event
ALTER TABLE galette_events_bookings
  ADD COLUMN reminder_date date default NULL;
