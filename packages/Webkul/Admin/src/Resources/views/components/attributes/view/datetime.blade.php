{{--
    AZIMIO 9.6.3: as for the date attribute — the value stays ISO and the
    inline control renders it in the Tanzanian form itself.
--}}
<x-admin::form.control-group.controls.inline.datetime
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
