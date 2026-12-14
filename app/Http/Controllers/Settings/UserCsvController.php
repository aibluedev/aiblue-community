<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Identity\UserCsv;
use App\Platform\Identity\UserDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class UserCsvController extends Controller
{
    private function root(Request $r): string
    {
        return $r->route('workspace') ? '/tenants/'.$r->route('tenant').'/workspaces/'.$r->route('workspace').'/administration/users/csv' : '/operator/users/csv';
    }

    public function index(Request $r, UserDirectory $users, UserCsv $csv): Response
    {
        $w = is_string($r->route('workspace')) ? $r->route('workspace') : null;
        $users->authorize($w);
        $data = $r->validate(['operation' => ['nullable', 'uuid'], 'page' => ['nullable', 'integer', 'between:1,100000']]);

        return Inertia::render('management/user-csv', ['workspace' => $w ? DB::table('workspaces')->where('id', $w)->first(['id', 'tenant_id', 'name']) : null, 'workspaces' => $w ? [] : $users->workspaces(), 'operation' => isset($data['operation']) ? $csv->view($data['operation'], $w, (int) ($data['page'] ?? 1)) : null]);
    }

    public function template(Request $r, UserDirectory $users): \Illuminate\Http\Response
    {
        $users->authorize($r->route('workspace'));

        return response("\xEF\xBB\xBFemail,name,role\r\nsynthetic@example.test,Synthetic member,member\r\n", 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="users-template.csv"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function preview(Request $r, UserCsv $csv): RedirectResponse
    {
        $d = $r->validate(['file' => ['required', 'file', 'max:1024', 'extensions:csv,txt'], 'delimiter' => ['required', 'in:comma,semicolon'], 'duplicates' => ['required', 'in:skip,reject']]);
        $id = $csv->preview($r->route('workspace'), $d['file']->get(), $d['delimiter'] === 'comma' ? ',' : ';', $d['duplicates']);

        return redirect($this->root($r).'?operation='.$id);
    }

    public function confirm(Request $r, UserCsv $csv): RedirectResponse
    {
        $r->validate(['send_invitations' => ['required', 'accepted']]);
        $csv->confirm($r->route('workspace'), $r->route('operation'));

        return redirect($this->root($r).'?operation='.$r->route('operation'));
    }

    public function export(Request $r, UserCsv $csv): RedirectResponse
    {
        $d = $r->validate(['delimiter' => ['required', 'in:comma,semicolon']]);
        $id = $csv->export($r->route('workspace'), $d['delimiter'] === 'comma' ? ',' : ';');

        return redirect($this->root($r).'?operation='.$id);
    }

    public function download(Request $r, UserCsv $csv): \Illuminate\Http\Response
    {
        return response($csv->download($r->route('operation'), $r->route('workspace')), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="users.csv"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
