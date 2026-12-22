<?php

namespace App\Http\Traits;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Convenience trait for API controllers.
 */
trait ApiResponder
{
    protected function ok(mixed $data = null, string $message = 'OK', int $status = 200): JsonResponse
    {
        return ApiResponse::success($data, $message, $status);
    }

    protected function created(mixed $data = null, string $message = 'Creado correctamente'): JsonResponse
    {
        return ApiResponse::created($data, $message);
    }

    protected function noContent(): JsonResponse
    {
        return ApiResponse::noContent();
    }

    protected function error(string $message = 'Ocurrió un error', int $status = 400, mixed $errors = null): JsonResponse
    {
        return ApiResponse::error($message, $status, $errors);
    }

    protected function paginated(LengthAwarePaginator $paginator, mixed $resource = null): JsonResponse
    {
        return ApiResponse::paginated($paginator, $resource);
    }

    protected function unauthorized(string $message = 'No autenticado'): JsonResponse
    {
        return ApiResponse::unauthorized($message);
    }

    protected function forbidden(string $message = 'Acceso denegado'): JsonResponse
    {
        return ApiResponse::forbidden($message);
    }

    protected function notFound(string $message = 'Datos no encontrados'): JsonResponse
    {
        return ApiResponse::notFound($message);
    }

    protected function validationError(mixed $errors, string $message = 'La validación falló'): JsonResponse
    {
        return ApiResponse::validationError($errors, $message);
    }
}
