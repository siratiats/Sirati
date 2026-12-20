<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown in non-HTTP (console/queue) contexts when required runtime
 * configuration is missing or invalid under the fail-closed policy.
 */
final class ConfigurationUnavailable extends RuntimeException {}
