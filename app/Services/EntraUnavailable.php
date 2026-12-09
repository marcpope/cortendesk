<?php

namespace App\Services;

/**
 * Microsoft Graph could not answer: not configured, unreachable, or it
 * refused (no consent, bad secret). Callers that decide access fail closed.
 */
class EntraUnavailable extends \RuntimeException {}
