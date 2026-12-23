<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Shared bits of the nutrition controllers: the request's Context and a date from the path. */
abstract class NutritionController extends Controller
{
    protected function ctx(Request $request): Context
    {
        return Context::for($request->user());
    }

    /** A YYYY-MM-DD from the path that is a real calendar date, else 404. */
    protected function date(string $date): string
    {
        abort_unless(Dates::valid($date), 404);

        return $date;
    }

    /** A date from the query (?date= or ?week=), or today; an unreadable one falls back to today. */
    protected function queryDate(Request $request, string $key, Context $ctx): string
    {
        $value = $request->query($key);

        return is_string($value) && Dates::valid($value) ? $value : $ctx->today;
    }
}
