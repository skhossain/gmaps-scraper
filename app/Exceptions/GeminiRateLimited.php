<?php

namespace App\Exceptions;

use RuntimeException;

/** Gemini answered 429 / 503: the free tier's per-minute or per-day limit, or the model is overloaded. Try again later. */
class GeminiRateLimited extends RuntimeException {}
