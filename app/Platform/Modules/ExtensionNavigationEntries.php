<?php

namespace App\Platform\Modules;

use App\Contracts\ExtensionNavigation;
use Illuminate\Http\Request;

final class ExtensionNavigationEntries
{
    /** @return list<array{id:string,label:string,icon:string,href:string,children:list<array{label:string,href:string}>}> */
    public function forRequest(Request $request): array
    {
        if ($request->user() === null) {
            return [];
        }

        $entries = [];
        foreach (app()->tagged(ExtensionNavigation::class) as $contributor) {
            $entry = $contributor->entry($request);
            if ($entry === null || ! $this->local($entry['href']) || isset($entries[$entry['id']])) {
                continue;
            }
            $entry['children'] = array_values(array_filter($entry['children'], fn (array $child) => $this->local($child['href'])));
            $entries[$entry['id']] = $entry;
        }

        return array_values($entries);
    }

    private function local(string $href): bool
    {
        return preg_match('~\A/(?![/\\\\])[^\\\\\x00-\x20]*\z~D', $href) === 1;
    }
}
