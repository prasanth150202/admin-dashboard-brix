<?php

namespace App\Services\Outbound;

use App\Models\FeatureRequest;
use App\Models\PartnerApp;
use App\Models\Setup;
use App\Models\Shop;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;

/** The JSON shapes sent in webhooks. Earnings are never included. */
class Payloads
{
    public static function store(?Shop $shop): ?array
    {
        return $shop ? [
            'id' => $shop->id,
            'domain' => $shop->myshopify_domain,
            'name' => $shop->name,
            'owner_name' => $shop->owner_name,
            'email' => $shop->email,
            'contact_email' => $shop->contact_email,
            'phone' => $shop->phone,
            'country' => $shop->country,
            'shopify_plan' => $shop->shopify_plan,
            'type' => $shop->kind_override ?? $shop->kind,
            'url' => route('stores.show', $shop),
        ] : null;
    }

    public static function app(?PartnerApp $app): ?array
    {
        return $app ? ['id' => $app->id, 'partner_app_id' => $app->partner_app_id, 'name' => $app->name] : null;
    }

    public static function user(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }

    public static function ticket(Ticket $ticket): array
    {
        return [
            'id' => $ticket->id,
            'number' => $ticket->number(),
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'source' => $ticket->source,
            // Set for chat tickets: the app's own chat ID, so a reply can go back into that chat.
            'conversation_id' => $ticket->external_ref,
            'requester' => ['name' => $ticket->requester_name, 'email' => $ticket->requester_email],
            'shop_domain' => $ticket->shop_domain,
            'store' => self::store($ticket->shop),
            'app' => self::app($ticket->app),
            'assignee' => self::user($ticket->assignee),
            'url' => route('tickets.show', $ticket),
        ];
    }

    public static function message(TicketMessage $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->user_id ? 'team' : ($message->sender ?: 'merchant'),
            'author' => ['name' => $message->author_name, 'email' => $message->author_email],
            'body' => $message->body,
            // Link buttons to show under the message: [{label, url}].
            'buttons' => $message->buttons ?? [],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    public static function setup(Setup $setup): array
    {
        return [
            'id' => $setup->id,
            'status' => $setup->status,
            'store' => self::store($setup->shop),
            'app' => self::app($setup->app),
            'assignee' => self::user($setup->assignee),
            'assigned_by' => self::user($setup->assigner),
            'due_on' => $setup->due_on?->toDateString(),
            'completed_at' => $setup->completed_at?->toIso8601String(),
            'url' => route('setups.show', $setup),
        ];
    }

    public static function feature(FeatureRequest $feature): array
    {
        return [
            'id' => $feature->id,
            'number' => $feature->number(),
            'title' => $feature->title,
            'description' => $feature->description,
            'status' => $feature->status,
            'priority' => $feature->priority,
            'app' => self::app($feature->app),
            'store' => self::store($feature->shop),
            'requested_by' => self::user($feature->requester),
            'assignee' => self::user($feature->assignee),
            'due_on' => $feature->due_on?->toDateString(),
            'url' => route('features.show', $feature),
        ];
    }
}
