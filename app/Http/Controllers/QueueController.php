<?php

namespace App\Http\Controllers;

use App\Models\QueueSession;
use App\Models\VirtualQueue;
use Illuminate\View\View;

class QueueController extends Controller
{
    public function show(VirtualQueue $virtualQueue): View
    {
        return view('pages.queue.show', ['virtualQueue' => $virtualQueue]);
    }

    public function settings(VirtualQueue $virtualQueue): View
    {
        return view('pages.queue.settings', ['virtualQueue' => $virtualQueue]);
    }

    public function servicePoints(VirtualQueue $virtualQueue): View
    {
        return view('pages.queue.service-points', ['virtualQueue' => $virtualQueue]);
    }

    public function access(VirtualQueue $virtualQueue): View
    {
        return view('pages.queue.access', ['virtualQueue' => $virtualQueue]);
    }

    public function sessions(VirtualQueue $virtualQueue): View
    {
        return view('pages.queue.sessions', ['virtualQueue' => $virtualQueue]);
    }

    public function session(VirtualQueue $virtualQueue, QueueSession $session): View
    {
        return view('pages.queue.session', [
            'virtualQueue' => $virtualQueue,
            'session' => $session->load(['openedBy', 'closedBy']),
        ]);
    }
}
