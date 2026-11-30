<?php

namespace GDriveBackup\OAuth;

/** A safe, user-facing OAuth/transport failure. Never includes response bodies. */
final class OAuthException extends \RuntimeException
{
    /** @var string */
    private $oauthError;

    /** @var int|null */
    private $httpStatus;

    public function __construct(string $message, string $oauthError = '', ?int $httpStatus = null)
    {
        parent::__construct($message);
        $this->oauthError = $oauthError;
        $this->httpStatus = $httpStatus;
    }

    public function oauthError(): string
    {
        return $this->oauthError;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
