<?php

namespace App\Services;

/**
 * The console admin's delegated Graph token is missing or no longer valid:
 * they sign in again (SSO) to use the Entra people picker.
 */
class EntraSignInRequired extends EntraUnavailable {}
