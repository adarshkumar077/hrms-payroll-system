<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Exceptions\ApiExceptionRenderer;
use App\Http\Controllers\Controller;
use App\Services\Auth\AuthService;
use App\Services\Auth\BodyValidator as V;
use App\Services\Auth\FailedLoginLimiter;
use App\Services\Auth\SessionCookie;
use App\Support\AuthUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Port of apps/api/src/auth/auth.controller.ts (/api/v1/auth/*). POST routes answer 201 like Nest
 * (no @HttpCode in the Nest controller). Session transport: see SessionCookie.
 */
class AuthController extends Controller
{
    private const S = ['string' => true];

    private const OPT = ['optional' => true, 'string' => true];

    public function __construct(private readonly AuthService $auth) {}

    /** @return array{ip: ?string, ua: ?string} */
    private function meta(Request $request): array
    {
        return ['ip' => $request->ip(), 'ua' => $request->header('User-Agent')];
    }

    public function otpStatus(): JsonResponse
    {
        return $this->respond($this->auth->otpStatus());
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'mobile' => self::S + ['length' => [10, 15]],
            'companyId' => self::OPT,
        ]);

        return $this->respond($this->auth->requestOtp($dto, $request->ip()), 201);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'mobile' => self::S + ['length' => [10, 15]],
            'code' => self::S + ['length' => [4, 8]],
            'companyId' => self::OPT,
            'totpCode' => self::OPT,
        ]);

        return SessionCookie::deliver($request, $this->auth->verifyOtp($dto, $this->meta($request)), 201);
    }

    public function setupStatus(): JsonResponse
    {
        return $this->respond($this->auth->getSetupStatus());
    }

    public function setupSuperAdmin(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'email' => self::S + ['minLength' => 5],
            'mobile' => self::S + ['length' => [10, 15]],
            'displayName' => self::OPT,
            'password' => self::S + ['minLength' => 8],
            'confirmPassword' => self::S + ['minLength' => 8],
            'companyId' => self::OPT,
        ]);

        return SessionCookie::deliver($request, $this->auth->setupSuperAdmin($dto, $this->meta($request)), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'identifier' => self::OPT + ['minLength' => 3],
            'email' => self::OPT + ['minLength' => 3],
            'password' => self::S + ['minLength' => 5],
            'companyId' => self::OPT,
            'totpCode' => self::OPT,
        ]);
        $ip = $request->ip() ?? 'unknown';
        $limiter = new FailedLoginLimiter;
        $limiter->assertAllowed($ip);
        try {
            return SessionCookie::deliver($request, $this->auth->loginPassword($dto, $this->meta($request)), 201);
        } catch (ApiException $e) {
            if (in_array($e->getStatusCode(), [401, 403], true)) {
                $limiter->recordFailure($ip);
            }
            throw $e;
        }
    }

    public function refresh(Request $request): JsonResponse
    {
        $dto = V::validate($request, ['refreshToken' => self::OPT]);
        [$token, $source] = SessionCookie::readRefreshToken($request, $dto['refreshToken'] ?? null);
        if (! $token) {
            throw new ApiException(401, 'Missing refresh token');
        }
        // The cookie is an ambient credential: require the custom CSRF header too.
        if ($source === 'cookie') {
            SessionCookie::assertCsrfHeader($request);
        }
        try {
            $session = $this->auth->refresh($token, $this->meta($request));
        } catch (ApiException $e) {
            if ($source !== 'cookie' && ! SessionCookie::isWebClient($request)) {
                throw $e;
            }
            // A failed web refresh clears the cookie (same error body as any other failure).
            $response = ApiExceptionRenderer::render($e, $request);
            $response->headers->setCookie(SessionCookie::clearCookie());

            return $response;
        }

        // A cookie-based refresh is by definition the web client: rotate the cookie, omit from body.
        return SessionCookie::deliver($request, $session, 201, $source === 'cookie');
    }

    public function logout(Request $request): JsonResponse
    {
        $dto = V::validate($request, ['refreshToken' => self::OPT]);
        [$token, $source] = SessionCookie::readRefreshToken($request, $dto['refreshToken'] ?? null);
        if ($source === 'cookie') {
            SessionCookie::assertCsrfHeader($request);
        }
        $user = AuthUser::of($request);
        $response = $this->respond($this->auth->logout($user->id, $token), 201);
        if ($source === 'cookie' || SessionCookie::isWebClient($request)) {
            $response->headers->setCookie(SessionCookie::clearCookie());
        }

        return $response;
    }

    public function me(Request $request): JsonResponse
    {
        $user = AuthUser::of($request);

        return $this->respond($this->auth->me($user->id, $user->companyId));
    }

    public function setup2fa(Request $request): JsonResponse
    {
        $user = AuthUser::of($request);

        return $this->respond($this->auth->setup2faStart($user->id, $user->companyId), 201);
    }

    public function confirm2fa(Request $request): JsonResponse
    {
        $dto = V::validate($request, ['totpCode' => self::S + ['length' => [6, 6]]]);
        $user = AuthUser::of($request);

        return $this->respond($this->auth->setup2faConfirm($user->id, $user->companyId, $dto['totpCode']), 201);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'currentPassword' => self::S,
            'newPassword' => self::S + ['minLength' => 8],
            'confirmPassword' => self::S + ['minLength' => 8],
        ]);
        $user = AuthUser::of($request);

        return $this->respond($this->auth->changePassword(
            $user->id, $user->companyId, $dto['currentPassword'], $dto['newPassword'], $dto['confirmPassword'],
        ), 201);
    }

    public function changeUsername(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'username' => self::S + ['minLength' => 5],
            'currentPassword' => self::S,
        ]);
        $user = AuthUser::of($request);

        return $this->respond($this->auth->changeUsername($user->id, $user->companyId, $dto['username'], $dto['currentPassword']), 201);
    }

    public function listAdminUsers(Request $request): JsonResponse
    {
        return $this->respond($this->auth->listAdminUsers(AuthUser::of($request)));
    }

    public function createAdminUser(Request $request): JsonResponse
    {
        $dto = V::validate($request, [
            'email' => self::S + ['minLength' => 5],
            'mobile' => self::S + ['length' => [10, 15]],
            'displayName' => self::S,
            'password' => self::S + ['minLength' => 8],
            'confirmPassword' => self::S + ['minLength' => 8],
            'role' => ['in' => ['HR']],
        ]);

        return $this->respond($this->auth->createAdminUser(AuthUser::of($request), $dto), 201);
    }

    public function deactivateAdminUser(Request $request, string $id): JsonResponse
    {
        return $this->respond($this->auth->deactivateAdminUser(AuthUser::of($request), $id));
    }
}
