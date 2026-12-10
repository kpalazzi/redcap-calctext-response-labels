/**
 * CALCTEXT Response Labels — Online Designer JS
 *
 * Handles two scenarios:
 *
 * 1. PAGE LOAD — calls the AJAX endpoint immediately on ready, so label
 *    fields are created (or verified) as soon as the designer opens.
 *
 * 2. FIELD SAVE — a MutationObserver watches REDCap's field table for DOM
 *    changes that indicate a field was added or edited, then calls the AJAX
 *    endpoint to create, rename or update label fields.
 *
 * When a label field is created or renamed the page reloads so REDCap
 * redraws the field table. The banner messages are kept in sessionStorage
 * across that reload and shown once afterwards.
 *
 * calctextLabelsAjaxUrl, calctextLabelsProjectId and calctextLabelsCsrfToken
 * are passed from PHP.
 */
(function ($) {
    'use strict';

    if (typeof calctextLabelsAjaxUrl === 'undefined') return;

    var updateTimer   = null;
    var reloadPending = false;
    var inFlight      = false;  // a request is running
    var runAgain      = false;  // another change arrived while it ran
    var PENDING_KEY   = 'calctextLabelsPending_' + calctextLabelsProjectId;
    var MESSAGE_KEYS  = ['created', 'renamed', 'updated', 'relabelled', 'conflicts'];

    /**
     * Calls the module AJAX endpoint and displays banners for anything
     * that was created, renamed, updated or relabelled, or couldn't be made,
     * and for source fields with too many options for server-side calcs.
     *
     * Only one request runs at a time: two overlapping requests could both
     * see a label field as missing and create it twice. A change that
     * arrives mid-request triggers one more run once it finishes.
     */
    function runFormulaUpdate() {
        if (reloadPending) return;
        if (inFlight) {
            runAgain = true;
            return;
        }
        inFlight = true;

        $.ajax({
            url:      calctextLabelsAjaxUrl,
            method:   'POST',
            data:     {
                project_id:        calctextLabelsProjectId,
                redcap_csrf_token: calctextLabelsCsrfToken
            },
            dataType: 'json'
        })
            .done(function (response) {
                if (!response || response.status === 'error') {
                    console.error('CalctextResponseLabels: endpoint returned error', response);
                    return;
                }

                // New or renamed fields need the field table redrawn, so keep
                // the messages for after the reload rather than showing them now
                if ((response.created && response.created.length)
                    || (response.renamed && response.renamed.length)) {
                    savePending(response);
                    reloadWhenIdle();
                    return;
                }

                showMessages(response);
            })
            .fail(function (xhr, status, error) {
                console.error('CalctextResponseLabels: AJAX failed status=' + status + ' error=' + error);
                console.error('CalctextResponseLabels: response text=', xhr.responseText);
            })
            .always(function () {
                inFlight = false;
                if (runAgain) {
                    runAgain = false;
                    runFormulaUpdate();
                }
            });
    }

    /**
     * Shows one banner per kind of change. A new banner replaces an
     * earlier banner of the same kind; other banners stay until dismissed.
     */
    function showMessages(r) {
        if (r.created && r.created.length) {
            showBanner('created', 'success', r.created.length === 1
                ? 'Label field created: ' + code(r.created[0].field)
                  + ' (placed after ' + code(r.created[0].source) + ', hidden with @HIDDEN).'
                : 'Label fields created: '
                  + r.created.map(function (c) { return code(c.field); }).join(', ') + '.');
        }
        if (r.renamed && r.renamed.length) {
            var refs = [];
            r.renamed.forEach(function (c) { refs = refs.concat(c.references || []); });
            showBanner('renamed', 'success',
                'Label field renamed to match its source field: '
                + r.renamed.map(function (c) {
                    return code(c.from) + ' &rarr; ' + code(c.to);
                }).join(', ') + '.'
                + (refs.length
                    ? ' References to the old name updated in: ' + refs.map(code).join(', ') + '.'
                    : '')
                + ' Alerts, Data Quality rules, reports and survey settings aren\'t updated'
                + ' automatically; check them for the old name.');
        }
        if (r.updated && r.updated.length) {
            showBanner('updated', 'info',
                'Label field formula(s) updated (response options changed): '
                + r.updated.map(code).join(', ') + '.');
        }
        if (r.relabelled && r.relabelled.length) {
            showBanner('relabelled', 'info',
                'Label field label(s) updated: '
                + r.relabelled.map(code).join(', ') + '.');
        }
        // Only fields on the instrument that's open: the warning concerns
        // that field, and every instrument page reports the whole project
        var form    = new URLSearchParams(window.location.search).get('page');
        var toolong = (r.toolong || []).filter(function (t) { return t.form === form; });
        if (toolong.length) {
            showBanner('toolong', 'warning',
                toolong.map(function (t) {
                    return code(t.field) + ' has ' + t.choices + ' response options.';
                }).join(' ')
                + ' REDCap only fills in a label field with more than 900 options on'
                + ' forms and surveys, not on data import, the API or Data Quality'
                + ' rule H, so records added those ways keep a blank or old label.');
        }
        if (r.conflicts && r.conflicts.length) {
            showBanner('conflicts', 'warning',
                r.conflicts.map(function (c) {
                    return code(c.field) + ' already exists and wasn\'t created by this module,'
                        + ' so no label field was made for ' + code(c.source) + '.';
                }).join(' ')
                + ' Rename that field or change the suffix.');
        }
    }

    /**
     * Injects a dismissable alert banner before the field table.
     *
     * The close button uses the module's own click handler rather than
     * Bootstrap's data-dismiss / data-bs-dismiss, which differ between
     * Bootstrap versions across REDCap releases.
     */
    function showBanner(kind, type, message) {
        // The >900 options warning comes back on every run: leave it alone
        // if it's already showing the same text
        var existing = $('.calctext-labels-banner[data-kind="' + kind + '"]');
        if (existing.length === 1 && existing.data('message') === message) return;
        existing.remove();

        var banner = $(
            '<div class="alert alert-' + type + ' calctext-labels-banner" '
            + 'data-kind="' + kind + '" role="alert" '
            + 'style="position:relative;clear:both;margin:10px 0;padding-right:40px;">'
            + '<button type="button" class="calctext-labels-close" aria-label="Close" '
            + 'style="position:absolute;top:6px;right:10px;background:none;border:0;'
            + 'padding:2px 4px;font-size:20px;line-height:1;color:inherit;opacity:.6;cursor:pointer;">'
            + '&times;</button>'
            + '<b>CALCTEXT Response Labels:</b> ' + message
            + '</div>'
        ).data('message', message);
        // Above the instrument's field table; fall back to the top of the
        // page content if REDCap's markup ever changes
        var table = $('#questiontable, table.form_border, #design_forms_table').first();
        if (table.length) {
            table.before(banner);
        } else if ($('#center').length) {
            $('#center').prepend(banner);
        } else {
            $('body').prepend(banner);
        }
    }

    /** True for a banner element, or anything inside one. */
    function isOwnBanner(node) {
        var el = (node.nodeType === 1) ? node : node.parentElement;
        return !!(el && $(el).closest('.calctext-labels-banner').length);
    }

    function code(field) {
        return '<code>' + escapeHtml(String(field)) + '</code>';
    }

    function escapeHtml(str) {
        return str
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    // -------------------------------------------------------------------------
    // Messages kept across the page reload
    // -------------------------------------------------------------------------

    /**
     * Adds this response's messages to any already waiting, in case a
     * second save happens before the reload.
     */
    function savePending(r) {
        try {
            var p = JSON.parse(sessionStorage.getItem(PENDING_KEY) || '{}');
            MESSAGE_KEYS.forEach(function (k) {
                p[k] = (p[k] || []).concat(r[k] || []);
            });
            sessionStorage.setItem(PENDING_KEY, JSON.stringify(p));
        } catch (e) {
            // Storage unavailable (e.g. blocked by browser settings): the
            // reload still happens, the banner just isn't shown
        }
    }

    /** Shows and clears messages saved before the last reload. */
    function showPending() {
        try {
            var raw = sessionStorage.getItem(PENDING_KEY);
            if (!raw) return;
            sessionStorage.removeItem(PENDING_KEY);
            showMessages(JSON.parse(raw));
        } catch (e) { /* see savePending */ }
    }

    /**
     * Reloads the page, but not while a REDCap dialog is open — e.g. the
     * notice REDCap shows after a rename listing fields that reference the
     * old name. Waits until the user closes it.
     */
    function reloadWhenIdle() {
        if (reloadPending) return;
        reloadPending = true;
        (function check() {
            if ($('.ui-dialog:visible').length) {
                setTimeout(check, 500);
            } else {
                window.location.reload();
            }
        }());
    }

    // -------------------------------------------------------------------------

    $(document).on('click', '.calctext-labels-close', function () {
        $(this).closest('.calctext-labels-banner').remove();
    });

    $(document).ready(function () {

        showPending();

        // --- Scenario 1: run immediately on page load ---
        runFormulaUpdate();

        // --- Scenario 2: watch for field saves via MutationObserver ---
        // REDCap updates the field table rows after every field add/edit/delete.
        // We watch for childList mutations and debounce them into a single
        // AJAX call, avoiding the fragility of parsing REDCap's AJAX
        // responses (which vary across REDCap versions).
        //
        // Watch the container *around* the field table: after a field is
        // deleted or moved, REDCap replaces the whole table (the innerHTML of
        // #draggablecontainer_parent), so an observer on the table itself
        // would stop seeing any later saves until the page was reloaded.
        var observeTarget = document.getElementById('draggablecontainer_parent')
                         || document.getElementById('draggablecontainer')
                         || document.querySelector('table.form_border tbody');

        if (!observeTarget) return;

        var observer = new MutationObserver(function (mutations) {
            // Only react to node additions or removals (field row changes),
            // not attribute tweaks (hover states, etc.). The module's own
            // banners sit inside the watched area, so adding or closing one
            // is ignored; otherwise a banner shown on every run (the >900
            // options warning) would start the next run, endlessly.
            var hasStructuralChange = mutations.some(function (m) {
                if (m.type !== 'childList') return false;
                var nodes = Array.prototype.slice.call(m.addedNodes)
                    .concat(Array.prototype.slice.call(m.removedNodes));
                return nodes.some(function (n) { return !isOwnBanner(n); });
            });

            if (!hasStructuralChange) return;

            // Debounce — REDCap can fire multiple mutations for one save,
            // so wait until they settle before calling the endpoint.
            clearTimeout(updateTimer);
            updateTimer = setTimeout(runFormulaUpdate, 600);
        });

        observer.observe(observeTarget, {
            childList: true,
            subtree:   true
        });
    });

}(window.jQuery));
