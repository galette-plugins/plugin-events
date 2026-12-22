/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/* Event form: activities are attached or detached once one has been chosen */
var _eventsActivities = function() {
    $('#add_activity, #remove_activity, #create_activity').on('click', function(e) {
        var $button = $(this);
        if ($.trim($('#' + $button.attr('aria-controls')).val()) !== '') {
            return;
        }
        e.preventDefault();
        $.modal({
            content: $button.data('message'),
            class: 'tiny',
            actions: [{
                text: $button.data('close'),
                icon: 'times',
                class: 'icon labeled cancel'
            }]
        }).modal('show');
    });
    //enter key creates the activity that has been typed
    $('#new_activity').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $('#create_activity').trigger('click');
        }
    });
};

/* Event form: times are hidden for all day events, period is shown as it will be displayed */
var _eventsWhen = function() {
    var $when = $('#event_when');
    if (!$when.length) {
        return;
    }
    var $allDay = $('#all_day');
    var value = function(id) {
        return $.trim($('#' + id).val());
    };
    //same rules as Event::getPeriod(); dates are already in the displayed format
    var update = function() {
        var allDay = $allDay.is(':checked');
        $when.find('.event-time').toggleClass('displaynone', allDay);
        var beginDate = value('begin_date');
        var endDate = value('end_date') || beginDate;
        var beginTime = allDay ? '' : value('begin_time');
        var endTime = allDay ? '' : value('end_time');
        var begin = beginDate + (beginTime ? ' ' + beginTime : '');
        var period;
        if (beginDate === endDate) {
            period = (!endTime || endTime === beginTime) ? begin : begin + ' – ' + endTime;
        } else {
            period = begin + ' – ' + endDate + (endTime ? ' ' + endTime : '');
        }
        $('#event_period').text(period);
    };
    $allDay.on('change', update);
    $when.on('input change', 'input', update);
    //dates picked in the calendar popup do not trigger any event on their field
    $(document).on('click keyup', '.ui.popup', function() {
        setTimeout(update);
    });
    update();
};

/* Event form: group is chosen only for events restricted to a group */
var _eventsVisibility = function() {
    var $choices = $('#event_visibility input[name="visibility"]');
    $choices.on('change', function() {
        var $checked = $choices.filter(':checked');
        $('#group_field').toggleClass('displaynone', $checked.val() !== 'group');
        $('#visibility_help')
            .text($checked.data('help'))
            .toggleClass('warning', $checked.val() === 'public')
            .toggleClass('info', $checked.val() !== 'public');
    });
};

/* Calendar: first subscription opens the calendar application at once, address changes are confirmed */
var _eventsSubscription = function() {
    $('#feed_regenerate').on('submit', function(event) {
        var form = this;
        var $form = $(form);
        event.preventDefault();
        $.modal({
            title: $form.data('title'),
            content: $form.data('confirm'),
            class: 'tiny',
            actions: [{
                text: $form.data('cancel'),
                class: 'cancel'
            }, {
                text: $form.data('ok'),
                class: 'primary',
                click: function() {
                    //native submit, without this handler
                    form.submit();
                }
            }]
        }).modal('show');
    });

    //how to subscribe, from each calendar application
    var $help = $('#subscription_help');
    $help.find('.tabular.menu .item').tab({context: $help});
    $('[data-subscription-help]').on('click', function() {
        $help.modal('show');
    });
    $('#feed_subscribe').on('submit', function(event) {
        var $form = $(this);
        event.preventDefault();
        $.post($form.attr('action'))
            .done(function(urls) {
                window.location.href = urls.webcal;
                //back on the calendar, with the menu of the new subscription
                setTimeout(function() {
                    window.location.href = $form.data('back');
                }, 1500);
            })
            .fail(function() {
                $form.off('submit')[0].submit();
            });
    });
};

/* Public events: details open in a window, from the list or from the calendar */
var _eventsPublicDetails = function() {
    var $modal = $('#public_event');
    if (!$modal.length) {
        return;
    }
    var show = function(id) {
        var $item = $('#public_event_' + id);
        if (!$item.length) {
            return;
        }
        $modal.find('.header').text($item.find('.public-event-open').text());
        $modal.find('.content').empty().append($item.find('template.public-event-details')[0].content.cloneNode(true));
        $modal.find('[data-action="ics"]').attr('href', $item.data('ics'));
        $modal.modal('show');
    };
    $('#events_list').on('click', '.public-event', function(event) {
        if (!$(event.target).closest('a').length) {
            show(this.id.replace('public_event_', ''));
        }
    });
    //sent by the calendar script
    $(document).on('galette-events:show', function(event, id) {
        show(id);
    });
};

/* Booking form: choosing another event loads its activities, the rest of the form is left as is */
var _eventsBookingEvent = function() {
    var $activities = $('#booking_activities');
    if (!$activities.length) {
        return;
    }
    var request = 0;
    //whole form is reloaded instead, as without script
    var reload = function($event) {
        $event.closest('form')[0].submit();
    };
    $('#modifform #event').on('change', function() {
        var $event = $(this);
        var id = parseInt($event.val(), 10);
        //answers may come in another order
        var current = ++request;
        //activities on screen are not the ones of the chosen event until they are loaded
        var $save = $event.closest('form').find('[name="save"]');
        $save.prop('disabled', id > 0);
        if (!(id > 0)) {
            $activities.empty();
            $('#booking_amount').empty();
            return;
        }
        var checked = $activities.find('input:checked').map(function() {
            return this.value;
        }).get();
        $activities.attr('aria-busy', 'true');
        $.get($activities.data('url').replace(/0$/, id))
            .done(function(html) {
                if (current !== request) {
                    return;
                }
                if (/<html[\s>]/i.test(html)) {
                    //session has expired: answer is the login page
                    reload($event);
                    return;
                }
                $activities.html(html).removeAttr('aria-busy');
                $save.prop('disabled', false);
                //activities both events have stay checked
                $activities.find('input[type="checkbox"]:enabled').each(function() {
                    this.checked = this.checked || checked.indexOf(this.value) !== -1;
                });
                $activities.trigger('galette-events:loaded');
            })
            .fail(function() {
                if (current === request) {
                    reload($event);
                }
            });
    });
};

/* Booking form: amount follows attendees and activities, unless another one has been entered */
var _eventsBookingAmount = function() {
    var $amount = $('#booking_amount');
    if (!$amount.length) {
        return;
    }
    var $form = $amount.closest('form');
    var $field = $form.find('#amount');
    var getProposed = function() {
        return String($amount.find('[data-amount]').attr('data-amount') || '');
    };
    var proposed = getProposed();
    var request = 0;
    var update = function() {
        var id = parseInt($form.find('[name="event"]').val(), 10);
        var current = ++request;
        if (!(id > 0)) {
            return;
        }
        $.get($amount.data('url').replace(/0$/, id), {
            booking: $amount.data('booking'),
            people: $form.find('#number_people').val(),
            activities: $form.find('#booking_activities input:checked').map(function() {
                return this.value;
            }).get()
        }).done(function(html) {
            //answers may come in another order
            if (current !== request) {
                return;
            }
            $amount.html(html);
            var entered = $.trim($field.val()).replace(',', '.');
            if (!$form.find('#paid').is(':checked') && (entered === '' || Number(entered) === Number(proposed || NaN))) {
                $field.val(getProposed());
            }
            proposed = getProposed();
        });
    };
    $form.on('change', '#number_people, #booking_activities input', update);
    $form.on('galette-events:loaded', update);
};

/* Bookings list: mailing to the members of selected bookings */
var _sendmail = function() {
    $('#listform')
        .append('<input type="hidden" name="sendmail" value="true"/>')
        .append('<input type="hidden" name="mailing_new" value="true"/>')
        .append('<input type="hidden" name="mailing" value="true"/>')
        .trigger('submit');
};

/* Bookings list: payment type of selected bookings is chosen on next page */
var _eventsPayment = function() {
    $('#listform')
        .append('<input type="hidden" name="payment" value="true"/>')
        .trigger('submit');
};

$(function() {
    _eventsActivities();
    _eventsBookingEvent();
    _eventsBookingAmount();
    _eventsWhen();
    _eventsVisibility();
    _eventsSubscription();
    _eventsPublicDetails();
});
