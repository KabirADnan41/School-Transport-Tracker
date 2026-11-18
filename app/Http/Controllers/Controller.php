<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

abstract class Controller
{
    /** 404 unless the record belongs to the signed-in user's provider. */
    protected function ownedBy(Model $model, Request $request): void
    {
        abort_unless($model->provider_id === $request->user()->provider_id, 404);
    }

    /** Phones are stored the way LoginController reads them: no spaces, dashes or brackets. */
    protected function normalizePhone(?string $phone): ?string
    {
        $phone = preg_replace('/[\s\-()]/', '', (string) $phone);

        return $phone === '' ? null : $phone;
    }
}
