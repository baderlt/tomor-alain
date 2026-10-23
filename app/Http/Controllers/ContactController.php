<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactRequest;
use App\Models\ContactMessage;
use App\Services\AdminContactMessageNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ContactController extends Controller
{
    public function create(): View
    {
        return view('store.contact');
    }

    public function store(ContactRequest $request, AdminContactMessageNotifier $notifier): RedirectResponse
    {
        $message = ContactMessage::create($request->validated());
        $notifier->notify($message);

        return back()->with('success', __('store.message_sent'));
    }
}
