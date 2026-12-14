<?php

namespace App\Contracts;

use Illuminate\Http\Request;

/** Read-only navigation contributions from compiled official extensions. */
interface ExtensionNavigation
{
    /**
     * Return only destinations available to the authenticated actor in the verified context.
     *
     * @return array{id:string,label:string,icon:string,href:string,children:list<array{label:string,href:string}>}|null
     */
    public function entry(Request $request): ?array;
}
