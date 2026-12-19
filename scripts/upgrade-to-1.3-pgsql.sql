--
-- This file is part of Galette Events plugin (https://galette.eu).
-- SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
-- SPDX-License-Identifier: GPL-3.0-or-later
--

-- Maximum number of attendees, and last day to book; none when they are not limited
ALTER TABLE galette_events_events
  ADD COLUMN capacity integer default NULL,
  ADD COLUMN booking_deadline date default NULL;
