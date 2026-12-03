(function ($) {
    'use strict';

    var pendingKey = 'ultracachePendingVariationSubmit';
    var ownerKey = 'ultracacheVariationButtonOwner';

    function attributeSelection($form) {
        var values = [];
        var complete = true;
        $form.find('select[name^="attribute_"]').each(function () {
            var value = String($(this).val() || '');
            values.push([this.name, value]);
            if (!value) { complete = false; }
        });
        return values.length && complete ? JSON.stringify(values) : '';
    }

    function variationId($form) {
        return parseInt($form.find('input.variation_id').first().val(), 10) || 0;
    }

    function noteExternalChanges(owner, records) {
        for (var i = 0; i < records.length; i++) {
            if (records[i].attributeName === 'disabled') { owner.externalDisabled = true; }
            if (records[i].attributeName === 'aria-busy') { owner.externalBusy = true; }
        }
    }

    function beginPending($form, event, selection) {
        if ($form.data(pendingKey)) { return; }
        var button = $form.find('.single_add_to_cart_button').get(0);
        var nativeEvent = event.originalEvent || event;
        var owner = { button: button, submitter: nativeEvent.submitter || null, selection: selection, observer: null };
        if (button) {
            owner.disabled = button.disabled;
            owner.busy = button.getAttribute('aria-busy');
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            // Observe after our writes. Even another disabled=true write must
            // keep its owner's state when this pending operation releases.
            if (typeof window.MutationObserver === 'function') {
                owner.observer = new window.MutationObserver(function (records) { noteExternalChanges(owner, records); });
                owner.observer.observe(button, { attributes: true, attributeFilter: ['disabled', 'aria-busy'] });
            }
        }
        $form.data(ownerKey, owner).data(pendingKey, true);
    }

    function clearPending($form) {
        var owner = $form.data(ownerKey);
        $form.removeData(pendingKey).removeData(ownerKey);
        if (!owner) { return null; }
        if (owner.observer) {
            noteExternalChanges(owner, owner.observer.takeRecords());
            owner.observer.disconnect();
        }
        if (owner.button) {
            if (!owner.externalDisabled) { owner.button.disabled = owner.disabled; }
            if (!owner.externalBusy) {
                if (owner.busy === null) { owner.button.removeAttribute('aria-busy'); }
                else { owner.button.setAttribute('aria-busy', owner.busy); }
            }
        }
        return owner;
    }

    function unavailable(variation) {
        return !variation || variation.is_purchasable === false || variation.is_in_stock === false
            || variation.variation_is_visible === false || variation.variation_is_active === false;
    }

    $(document).on('submit.ultracacheVariationGuard', 'form.variations_form', function (event) {
        var $form = $(this);
        var selection = attributeSelection($form);
        if (variationId($form) > 0 || !selection) { return; }
        event.preventDefault();
        event.stopImmediatePropagation();
        beginPending($form, event, selection);
    });

    $(document).on('found_variation.ultracacheVariationGuard', 'form.variations_form', function (event, variation) {
        var $form = $(this);
        if ($form.data(pendingKey) && unavailable(variation)) { clearPending($form); }
        // Woo sets variation_id here, but updates availability/button classes
        // later in show_variation. Keep the submission pending until that event.
    });

    $(document).on('show_variation.ultracacheVariationGuard', 'form.variations_form', function (event, variation, purchasable) {
        var $form = $(this);
        if (!$form.data(pendingKey)) { return; }
        var owner = clearPending($form);
        var form = this;
        var button = $form.find('.single_add_to_cart_button').get(0);
        if (!owner || !button || button !== owner.button || form.isConnected === false || button.disabled
            || purchasable !== true || unavailable(variation) || variationId($form) <= 0
            || variationId($form) !== Number(variation.variation_id) || attributeSelection($form) !== owner.selection
            || $(button).is('.disabled, .wc-variation-selection-needed, .wc-variation-is-unavailable')) { return; }
        var submitter = owner.submitter;
        if (submitter && (submitter.form !== form || submitter.disabled
            || !/^(submit|image)$/.test(String(submitter.type || '').toLowerCase()))) { return; }
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter || undefined);
        } else {
            // Retain submitter information without bypassing other submit handlers.
            var resumed = $.Event('submit');
            resumed.submitter = submitter;
            $form.trigger(resumed);
        }
    });

    $(document).on('reset_data.ultracacheVariationGuard hide_variation.ultracacheVariationGuard', 'form.variations_form', function () {
        var $form = $(this);
        if ($form.data(pendingKey)) { clearPending($form); }
    });
}(jQuery));
