<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

/**
 * A request that did not succeed. getKind():
 * - invalid: stopped here before anything was sent (bad input or settings).
 * - refused: SpringEdge or WhatsApp refused it. Nothing was sent or charged.
 * - retry:   too many calls (HTTP 429). Nothing was sent; try later with the same Idempotency-Key.
 * - unknown: no clear answer (timeout, 409, 5xx). It MAY have been sent: check the status, never resend blindly.
 */
class WhatsAppException extends \RuntimeException
{
    /** @var string */
    private $kind;
    /** @var int|null */
    private $errorCode;
    /** @var int|null */
    private $httpStatus;
    /** @var string|null */
    private $details;
    /** @var int|null */
    private $retryAfter;

    public function __construct($message, $kind, $errorCode = null, $httpStatus = null, $details = null, $retryAfter = null)
    {
        parent::__construct((string) $message);
        $this->kind = $kind;
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->details = $details;
        $this->retryAfter = $retryAfter;
    }

    /** @return string invalid|refused|retry|unknown */
    public function getKind()
    {
        return $this->kind;
    }

    /** @return int|null WhatsApp/SpringEdge error code, e.g. 131047 */
    public function getErrorCode()
    {
        return $this->errorCode;
    }

    /** @return int|null */
    public function getHttpStatus()
    {
        return $this->httpStatus;
    }

    /** @return string|null What was wrong, in plain words */
    public function getDetails()
    {
        return $this->details;
    }

    /** @return int|null Seconds from the Retry-After header */
    public function getRetryAfter()
    {
        return $this->retryAfter;
    }

    /** True when the message was certainly not sent, so sending an SMS instead cannot double up. */
    public function canFallBackToSms()
    {
        return $this->kind !== 'unknown';
    }
}
