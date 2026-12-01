@php
    if (! empty($value)) {
        if ($value instanceof \Carbon\Carbon) {
            $value = $value->format('Y-m-d');
        } elseif (is_string($value)) {
            $value = \Carbon\Carbon::parse($value)->format('Y-m-d');
        }
    }

    /**
     * AZIMIO 9.6.3: the value passed down stays ISO — it is what the
     * hidden input submits and what the server validates against
     * ^\d{4}-\d{2}-\d{2}$. The inline control renders it as dd/mm/yyyy
     * through its own `displayValue`, which it recomputes after an inline
     * edit; a label handed in from here would go stale instead.
     */
@endphp

<x-admin::form.control-group.controls.inline.date
    ::name="'{{ $attribute->code }}'"
    ::value="'{{ $value }}'"
    rules="required"
    position="left"
    :label="$attribute->name"
    ::errors="errors"
    :placeholder="$attribute->name"
    :url="$url"
    :allow-edit="$allowEdit"
/>