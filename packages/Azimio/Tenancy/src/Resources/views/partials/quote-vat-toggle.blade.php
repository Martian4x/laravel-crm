@php($vat = app(\Azimio\Tenancy\Support\Vat::class))

{{--
    9.6.2 — the VAT switch on the quote form.

    Shared by the create and edit forms so the two cannot drift apart. It
    expects the surrounding Vue component to expose `applyVat` and
    `vatRate`, which both quote forms declare.

    The checkbox carries a real `name`/`value`, so an ordinary form POST
    submits `apply_vat=1`. That is what RecalculateQuoteTotals reads when
    it does the sum server-side; the figures below are only a preview.

    A tenant with no VRN may not charge VAT, so the switch starts off and
    says where to set one rather than silently offering an 18% line.
--}}
<div class="flex w-full flex-col gap-1">
    <label
        class="flex w-full cursor-pointer items-center justify-between gap-x-5"
        for="apply_vat"
    >
        <span class="flex items-center gap-2">
            <input
                type="checkbox"
                id="apply_vat"
                name="apply_vat"
                value="1"
                v-model="applyVat"
                class="h-4 w-4 cursor-pointer rounded border-gray-300 text-brandColor focus:ring-brandColor dark:border-gray-700 dark:bg-gray-900"
            >

            @lang('azimio::app.quotes.apply-vat', ['rate' => $vat->rateLabel()])
        </span>
    </label>

    @unless ($vat->isRegistered())
        <span class="text-xs text-gray-500 dark:text-gray-400">
            @lang('azimio::app.quotes.apply-vat-no-vrn')
        </span>
    @endunless
</div>
