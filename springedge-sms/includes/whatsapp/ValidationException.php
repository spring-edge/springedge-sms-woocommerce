<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

class ValidationException extends WhatsAppException
{
    public function __construct($message)
    {
        parent::__construct($message, 'invalid', null, null, $message, null);
    }
}
