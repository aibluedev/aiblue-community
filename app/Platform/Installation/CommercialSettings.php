<?php

namespace App\Platform\Installation;

use App\Platform\Commerce\Currencies;
use App\Platform\Commerce\Money;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CommercialSettings
{
    /** @return array{version:string,default_currency:string,currencies:array<string,int>,examples:list<array{currency:string,pt_BR:string,en:string}>} */
    public function configuration(): array
    {
        AuthenticationSettings::authorize();
        $row = DB::table('installation_settings')->where('id', 1)->firstOrFail();

        return ['version' => $row->version, 'default_currency' => $row->default_currency, 'currencies' => Currencies::MINOR_UNITS, 'examples' => array_map(function ($currency) {
            $m = Money::fromMinor('1234567', $currency);

            return ['currency' => $currency, 'pt_BR' => $m->format('pt_BR'), 'en' => $m->format('en')];
        }, ['USD', 'JPY', 'KWD'])];
    }

    /** @param array<string,mixed> $data */
    public function save(array $data): void
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['version' => ['required', 'uuid'], 'default_currency' => ['required', Rule::in(array_keys(Currencies::MINOR_UNITS))]])->validate();
        DB::transaction(function () use ($d) {
            $row = DB::table('installation_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (! hash_equals($row->version, $d['version'])) {
                throw ValidationException::withMessages(['version' => 'installation_settings_changed']);
            }
            if ($row->default_currency === $d['default_currency']) {
                return;
            }
            $version = (string) Str::uuid();
            DB::table('installation_settings')->where('id', 1)->update(['default_currency' => $d['default_currency'], 'version' => $version, 'updated_by' => auth()->id(), 'updated_at' => now()]);
            ManagementEvents::record('installation.currency.updated.v1', null, ['previous_currency' => $row->default_currency, 'default_currency' => $d['default_currency'], 'previous_version' => $row->version, 'version' => $version, 'historical_values_converted' => false]);
        });
    }
}
