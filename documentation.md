---
title: Documentation
description: Event and booking management
---

This plugin provides:

* events management,
* associate activities with events,
* booking management, with prices, limited places, and emails to members,
* a calendar, with events for calendar applications,
* a public page listing the events you publish.

## Installation

First of all, download the plugin:

* [Get latest Events plugin!](https://github.com/galette-plugins/plugin-events/releases/latest)
* [Get Events plugin nightly build!](https://galette.eu/download/plugins/galette-plugin-events-dev.tar.bz2)

Extract the downloaded archive in Galette `plugins` directory. For example, under linux (replacing `{url}` and `{version}` with correct values):

```bash
$ cd /var/www/html/galette/plugins
$ wget {url}
$ tar xjvf galette-plugin-events-{version}.tar.bz2
```

## Database initialisation

In order to work, this plugin requires several tables in the database. See [Galette plugins management interface](https://doc.galette.eu/en/master/plugins/index.html#plugins-managment).

And this is finished; Events plugin is installed :)

## Upgrade to 3.0.0

Version 3.0.0 requires Galette 2.0. Back up your database, replace the plugin files, then update the plugin database from the plugins management page, as for the installation.

Your events and bookings are kept as they are: events have no limit of attendees, no booking deadline and no price until you set them, and amounts of existing bookings do not change.

Some habits change:

* **Emails are sent to members**, as soon as Galette itself sends emails: see [Emails](#emails) to turn them off, or to change their content,
* **Members change or cancel their bookings by themselves**, but no longer once the booking is paid or the event is closed; staff members and group managers still can,
* **Members no longer choose the date of their bookings**: it is the day they book,
* **Reminders** are sent by a command that has to run every day, see [Reminders](#reminders). Nothing is sent before you set it up.

## Plugin usage

When the plugin is installed, an `Events` group is added to Galette menu when a user is logged in. There are various possibilities that change depending on user profile (simple member, group manager, administrator, ...).

### Activities

You can define as much activities as you want, and associate them to an event. An activity may be an organized trip, a meal, a housing, ...

![The list of activities](images/list_activities.png)

An activity is composed with a name, a status and an optional comment. Its price is set on each event, since it may change from one to another.

To add a new activity, just click on "New activity" link:

![The form of a new activity](images/new_activity.png)

The calendar icon of the list adds an activity to one of the current or upcoming events you can edit.

### Events

Events are the main goal of the plugin. You can define several information, like a name, begin and ending dates, location, ...

![The form of a new event](images/new_event.png)

Name and begin date are mandatory. All other information are entirely optional.

The **Summary** presents the event in a few words, in lists and on public pages; when it is empty, the beginning of the comment is used instead. The **Comment** is shown in full in the event details.

The **When** part sets the dates and times of the event. Check **All day** for an event without times: time fields are then hidden, and times typed before are ignored. Otherwise, times are optional as well:

* **No begin time**: the event lasts all day long, from its begin date to its end date,
* **Begin time only**: the event is shown at its begin time, without end,
* **Begin and end times**: on a single day, the end time cannot be before the begin time.

An end time without begin time is refused. **Displayed as** shows, while you type, the period as it will appear in lists, in the calendar and on public pages.

> **Note** — Times, summary and the "Who can see it" choice appeared in version 3.0.0.

The **Bookings** part sets limits and price:

![The limits and price of an event](images/event_bookings.png)

* **Maximum number of attendees**: persons are counted, not bookings. Once the event is full, members cannot book it anymore; staff members, and managers of its group, still can, and are warned that there are too many attendees,
* **Booking deadline**: the last day to book. When it is empty, bookings are possible until the event begins,
* **Price per person**, without activities. Enter 0 for a free event; leave it empty not to display any price.

> **Note** — Limits and prices appeared in version 3.0.0.

The **Who can see it** part sets who has access to the event:

![Who can see an event](images/event_visibility.png)

* **Every member**: the event is available for all members,
* **A group**: only members and managers of the chosen group (and of its subgroups) will have access,
* **Public**: the event is available for all members, and is also published on Galette public pages, see [Public events](#public-events).

> **Note**
>
> Group managers do not get this choice: they must choose one of the groups they own, and cannot publish events.

You can attach one or several activities to each event, and for each one set if it is available, not available or even mandatory. Choose the activity to add, and click the button. Those who manage activities can also type the name of a new one, and create it at once. Each activity may have its own price per person.

![The activities attached to an event](images/event_activities.png)

> **Warning**
>
> Adding or removing activity from an event will reload the page and ask you to fill mandatory information. Nonetheless (and this is specified each time), the event **will not be stored** during this operation.
>
> Ensure you save the event :)

From Events list, you can edit, duplicate or remove entries, access to booking list, print the attendance sheet, export bookings as CSV, or download the event for calendar applications. Filter it on a name or a town, dates, a group, upcoming or past events, and open or closed ones. The date column shows the whole period of the event, with its times when it has some.

![The list of events](images/events_list.png)

**Duplicate** opens the form of a new event, with the same information, activities and prices, but without any booking nor deadline: change its dates, then save.

#### Event page

Click on the name of an event in the list to open its page: dates, place, price, activities, places left, and your own booking. From the calendar, click on the event, then on **See event**.

![The page of an event](images/event_page.png)

Those who manage the event also get the number of attendees and the payments; the menu next to the **Edit** button holds the other actions.

### Calendar

The `Calendar` entry of the menu displays the events you can see, by month or as daily, weekly and monthly lists. For members, it also shows past and closed events, that the events list leaves out. Click on an event to get its details:

![An event in the calendar](images/calendar_event.png)

From there, you can open the event page, edit the event (if you are allowed to), and book it or edit your booking, as long as it is possible.

### Calendar applications

Events can be added to calendar applications, such as Thunderbird, Google Calendar, Outlook or the calendar of your phone, using the iCalendar format (`.ics` files).

> **Note** — Added in version 3.0.0.

#### Download an event

Use the download icon of the events list, or **Add to my calendar** on the event page. You get a `.ics` file to open or import in your calendar application. It contains the dates and times of the event, its location, its comment, the activities it offers, and a link to book it.

A downloaded event is a copy: it will not change in your calendar application if the event is changed in Galette. Download it again, or subscribe instead.

#### Subscribe to events

A subscription keeps your calendar application up to date by itself. Use the **Subscribe** button of the calendar page: it adds the subscription in your default calendar application. The first time, it creates your personal subscription address.

The arrow next to the button gives other options:

![Subscription options](images/calendar_subscription.png)

* **Copy my subscription address**, to add it by hand as a calendar subscription (sometimes named "calendar from the Internet", or "new calendar from URL") in your application,
* **Change my subscription address…**, see below,
* **How to subscribe?** explains how to subscribe from the most common calendar applications:

![How to subscribe](images/subscription_help.png)

The subscription contains the same events as your calendar: events that are not restricted to a group, the ones of your groups, and the ones you have booked, closed ones included. Events ended for more than a year are left out. Texts are in your language.

Calendar applications refresh subscriptions on their own schedule; Galette asks for every hour, but some applications refresh less often (Google Calendar may take up to a day).

> **Warning**
>
> The subscription address is personal: anyone who knows it can see your events, without login. If it has been disclosed, use **Change my subscription address…**: once you confirm, the previous one stops working at once, and you will have to subscribe again with the new one.

The address stops working as well when the member account is disabled. Super administrator, who is not a member, has no subscription.

#### Times and time zone

Times are given to calendar applications in universal time (UTC), converted from the time zone of the server: each application then displays them in its own time zone. If times are shifted in calendar applications, the PHP time zone (`date.timezone` setting) of the server is probably not the one of your association; ask your host or administrator to fix it.

### Bookings

Bookings can be registered for each event. As we said before, simple members and groups managers will be limited to their groups events, or to the events that are not restricted to a group.

Adding a new booking can be achieved from the event page, or from the event bookings list.

![The form of a new booking](images/new_booking.png)

Bookings are closed once the event is marked as close, when the booking deadline or the begin date is over, or when the event is full. Administrators and staff members can always add new bookings.

Activities list is retrieved from the event; mandatory ones must of course be checked during booking.

#### Amounts

When prices are set, the amount is the number of persons, multiplied by the price of the event and of the chosen activities. Members see it, and cannot change it. Those who manage payments get it in the **Amount** field, and can enter another one, for a discount for example.

The amount is calculated again when the number of persons, the activities or the event of the booking change; it never changes once the booking is paid. Changing the price of an event has no effect on bookings already made.

#### My bookings

Members find their bookings from their dashboard.

![The bookings of a member](images/my_bookings.png)

They can change or cancel them as long as the event is open and the booking is not paid. Past that, they have to ask you.

#### Manage bookings

![The list of bookings](images/bookings_list.png)

You can filter bookings list per event, group of the member, payment type or payment status, or only get the ones without amount. Total number of attendees is at the bottom.

Check some bookings, then choose what to do **For the selection**, according to your rights:

* **send a mailing** to booked members, using the standard Galette mailing mechanism,
* **print an attendance sheet**, with the number of persons and the activities of each booking, and a column to sign,
* **export as CSV**, for a spreadsheet,
* **mark as paid**, with a payment type. Bookings that are already paid, or that have no amount, are left as they are.

### Emails

> **Note** — Added in version 3.0.0.

Members are sent an email:

* when their booking is made, changed or cancelled, by themselves or by someone else. A change of comment or payment is not worth an email,
* when the dates or the place of an event they booked change,
* when an event they booked is removed,
* a few days before the event, see below.

Nothing is sent about past events. Each email is written in the language of the member, and can be changed from the emails content page of Galette.

![Events preferences](images/preferences.png)

Administrators turn these emails off from the configuration menu, in the plugins settings. They are not sent either when emailing is disabled in Galette.

#### Reminders

Choose how many days before an event its attendees are reminded, 0 not to remind them. Reminders are sent by a command, that has to run once a day; with cron, for example (replacing `{path}` with the directory that holds both the `bin` and `galette` directories):

```
0 8 * * * php {path}/bin/console events:reminders
```

The address of your Galette must be set in its advanced configuration, for the links of these emails. Each booking is reminded once, and again if the event is moved to another day.

### Public events

Events can be shown to people who are not logged in, on a public page, with a subscription for calendar applications that requires no account.

> **Note** — Added in version 3.0.0.

To publish an event, choose **Public** in the **Who can see it** part of its form. Only events that are not restricted to a group can be public: an event limited to some members cannot be shown to anyone. Group managers, who must choose one of their groups, cannot publish events.

When public pages are enabled, the public pages menu gets an `Events` entry, that lists upcoming public events by month, with their dates, town, summary and activities; bookings and attendees are never shown. The **Calendar** button displays them in a calendar instead; the page remembers your choice.

![Public events page](images/public_events.png)

Click on an event name to get its details: full address with a link to a map, comment, and activities. **Add to my calendar** downloads the event for calendar applications, without any account.

![Public event details](images/public_event_details.png)

The **Subscribe** button adds all public events to a calendar application, and keeps them up to date; its arrow lets you copy the subscription address, or explains how to subscribe. This address is not personal: it is the same for everyone.

Who can see this page and its subscription is set with the other public pages visibilities, from Galette settings: the **Events** setting follows the default visibility unless you change it. See [who can see public pages](https://doc.galette.eu/en/master/usermanual/public_pages.html#who-can-see-them).
