<?php

namespace CharlesStOlive\FilamentTma\Http\Controllers;

use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Scopes\ClientScope;
use CharlesStOlive\FilamentTma\Support\HostedPanel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Un administrateur du Support choisit le client dont il regarde l'espace (`Support\HostedPanel`). */
class ObserveClientController
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(HostedPanel::canOpenAsObserver($request->user()), 403);

        HostedPanel::observe(Instance::query()->withoutGlobalScope(ClientScope::class)->where('is_hosted', true)->where('uid', (string) $request->input('client'))->firstOrFail());

        return redirect()->to(HostedPanel::url());
    }
}
