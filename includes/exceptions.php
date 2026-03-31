<?php
/**
 * Talent Diggers - Exception Classes
 * Typed exceptions met HTTP status codes
 */

if (!defined('ABSPATH')) {
    exit;
}

class TD_Exception extends Exception {
    protected int $httpCode;
    protected string $errorType;

    public function __construct(string $message, int $httpCode = 500, string $errorType = 'server_error', ?Throwable $previous = null) {
        $this->httpCode = $httpCode;
        $this->errorType = $errorType;
        parent::__construct($message, $httpCode, $previous);
    }

    public function getHttpCode(): int {
        return $this->httpCode;
    }

    public function getErrorType(): string {
        return $this->errorType;
    }

    public function toArray(): array {
        return [
            'error'   => true,
            'type'    => $this->errorType,
            'message' => $this->getMessage(),
            'code'    => $this->httpCode,
        ];
    }
}

// 400 Bad Request
class TD_ValidationException extends TD_Exception {
    public function __construct(string $message, ?Throwable $previous = null) {
        parent::__construct($message, 400, 'validation_error', $previous);
    }
}

// 401 Unauthorized
class TD_AuthException extends TD_Exception {
    public function __construct(string $message = 'Niet geautoriseerd', ?Throwable $previous = null) {
        parent::__construct($message, 401, 'auth_error', $previous);
    }
}

// 403 Forbidden
class TD_ForbiddenException extends TD_Exception {
    public function __construct(string $message = 'Toegang geweigerd', ?Throwable $previous = null) {
        parent::__construct($message, 403, 'forbidden', $previous);
    }
}

// 404 Not Found
class TD_NotFoundException extends TD_Exception {
    public function __construct(string $message = 'Niet gevonden', ?Throwable $previous = null) {
        parent::__construct($message, 404, 'not_found', $previous);
    }
}

// 429 Too Many Requests
class TD_RateLimitException extends TD_Exception {
    public function __construct(string $message = 'Te veel verzoeken. Probeer later opnieuw.', ?Throwable $previous = null) {
        parent::__construct($message, 429, 'rate_limit', $previous);
    }
}

// 500 Database Error
class TD_DatabaseException extends TD_Exception {
    public function __construct(string $message = 'Database fout', ?Throwable $previous = null) {
        parent::__construct($message, 500, 'database_error', $previous);
    }
}

// 502 External API Error
class TD_ExternalApiException extends TD_Exception {
    public function __construct(string $message, int $httpCode = 502, ?Throwable $previous = null) {
        parent::__construct($message, $httpCode, 'external_api_error', $previous);
    }
}
