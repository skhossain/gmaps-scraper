<?php

use Illuminate\Support\Facades\Broadcast;

// Private realtime channels. A user only receives what their permissions allow.
Broadcast::channel('App.Models.User.{id}', fn ($user, $id) => (string) $user->id === (string) $id); // call signalling for one agent
Broadcast::channel('calls', fn ($user) => $user->hasPermission('calls.receive'));                  // incoming calls ring here
Broadcast::channel('inbox', fn ($user) => $user->hasPermission('inbox.view'));                     // new WhatsApp messages / ticks
