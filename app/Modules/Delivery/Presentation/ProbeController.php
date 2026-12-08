<?php

namespace App\Modules\Delivery\Presentation;

use App\Modules\Delivery\Application\DestinationProbes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ProbeController
{
    public function __construct(private DestinationProbes $probes) {}

    public function issue(Request $request, string $workspace, string $destination): RedirectResponse
    {
        $request->validate(['confirm_send' => 'accepted']);
        $this->probes->issue($request->user(), $workspace, $destination);

        return redirect()->route('channels.index', $workspace);
    }

    public function confirm(Request $request, string $workspace, string $destination): RedirectResponse
    {
        $data = $request->validate(['verification_code' => 'required|string|regex:/^[0-9]{8}$/D']);
        if (! $this->probes->confirm($request->user(), $workspace, $destination, $data['verification_code'])) {
            throw ValidationException::withMessages(['verification_code' => 'Incorrect verification code.']);
        }

        return redirect()->route('channels.index', $workspace);
    }
}
