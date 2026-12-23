<?php

namespace App\Models\Enums;

/** Whose credential a user's AI runs on: their own subscription token, their own API key, or none. */
enum AiProvider: string
{
    use EnumValues;

    case Subscription = 'subscription';
    case ApiKey = 'api_key';
    case Disabled = 'disabled';
}
