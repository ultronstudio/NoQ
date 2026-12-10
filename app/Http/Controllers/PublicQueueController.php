<?php

namespace App\Http\Controllers;

use App\Models\VirtualQueue;
use App\Support\Queue\TicketCookie;
use App\Support\Queue\TrackingToken;
use Illuminate\Http\Response;

class PublicQueueController extends Controller
{
    public function show(VirtualQueue $virtualQueue): Response
    {
        $cookie = new TicketCookie($virtualQueue->id);

        // Issued before the first "join" so that repeated or parallel join
        // requests carry the same token and yield one ticket.
        if ($cookie->read() === null) {
            $cookie->write(TrackingToken::generate()->raw);
        }

        return response()
            ->view('pages.queue-public', ['virtualQueue' => $virtualQueue])
            ->header('Cache-Control', 'no-store, private');
    }
}
