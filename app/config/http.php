<?php

declare(strict_types=1);

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
function isAjaxRequest(): bool
{
    return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

function respondWithJson(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function respondToAjaxSuccess(string $message, array $data = []): void
{
    if (isAjaxRequest()) {
        respondWithJson(200, ['success' => true, 'message' => $message] + $data);
    }
}

function respondToAjaxError(string $message, int $status): void
{
    if (isAjaxRequest()) {
        respondWithJson($status, ['success' => false, 'message' => $message]);
    }
}
