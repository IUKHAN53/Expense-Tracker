<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Services\PlayBilling;
use Illuminate\Http\Request;
use RuntimeException;

/** Tells the app what happened to a subscription Google Play no longer lists on the phone. Nothing is stored. */
class SubscriptionController extends Controller
{
    public function __invoke(Request $request, PlayBilling $play)
    {
        $data = $request->validate(['purchase_token' => ['required', 'string', 'max:1024']]);

        try {
            return response()->json($play->status($data['purchase_token']));
        } catch (RuntimeException) {
            return response()->json(['message' => 'Couldn’t ask Google right now.'], 503);
        }
    }
}
