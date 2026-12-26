<?php

use App\Exceptions\BusinessLogicException;
use App\Http\Middleware\AppLocale;
use App\Models\User;
use App\Support\RpcResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            AppLocale::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('filament.app.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(BusinessLogicException::class);

        $exceptions->context(static function (): array {
            if (! Auth::hasUser()) {
                return [];
            }

            /** @var User $user */
            $user = Auth::user();

            return array_filter([
                'company_id' => $user->company_id,
                'store_id' => $user->store_id,
                'user_id' => $user->id,
            ], static fn (mixed $value): bool => $value !== null);
        });

        $exceptions->render(static function (BusinessLogicException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(
                    RpcResponse::error(message: $e->getMessage()),
                    422
                );
            }

            return null;
        });
    })->create();
