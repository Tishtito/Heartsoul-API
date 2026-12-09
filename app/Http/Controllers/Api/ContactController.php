<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ContactMessageReceived;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Public: the "Contact us" form on theheartsoul.co.ke. Messages go to info@theheartsoul.co.ke. */
class ContactController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        // Hidden "website" field: real visitors leave it empty, spam bots fill it in.
        if ($request->filled('website')) {
            return response()->json(['message' => 'Thank you. We will get back to you shortly.']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        $contact = ContactMessage::create([...$data, 'ip_address' => $request->ip()]);

        try {
            Mail::to(config('attendance.contact_email'))->send(new ContactMessageReceived($contact));
        } catch (\Throwable $e) {
            // The message is saved either way; a mail outage shouldn't lose the enquiry.
            Log::error('Contact form email failed', ['contact_id' => $contact->id, 'error' => $e->getMessage()]);
        }

        return response()->json(['message' => 'Thank you. We will get back to you shortly.'], 201);
    }
}
