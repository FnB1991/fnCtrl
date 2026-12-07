<?php

declare(strict_types=1);
/** an internal failure whose message is for the log only (never shown, never translated). */
if (!class_exists('FnInternalError', false)) {
    class FnInternalError extends RuntimeException
    {
    }
}
