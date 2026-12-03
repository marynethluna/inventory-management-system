<?php

namespace App\Services;

use App\Exceptions\PasswordResetException;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Notifications\PasswordResetCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordResetService
{
    private const EXPIRES_AFTER_MINUTES = 15;

    private const MAX_REQUESTS = 3;

    private const MAX_ATTEMPTS = 5;

    private const GENERIC_MESSAGE = 'If an account matches, we sent a 6-digit code and a reset link. It expires in 15 minutes.';

    /**
     * @return array{message: string, sent_to: string, expires_in: int, resend_after: int, demo_code?: string}
     */
    public function send(string $login, ?string $ipAddress): array
    {
        $normalizedLogin = Str::lower(trim($login));
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(64);
        $expiresAt = now()->addMinutes(self::EXPIRES_AFTER_MINUTES);

        $resetRequest = DB::transaction(function () use ($normalizedLogin, $code, $token, $expiresAt, $ipAddress): ?PasswordResetRequest {
            $user = User::query()
                ->where('email', $normalizedLogin)
                ->lockForUpdate()
                ->first();

            if (! $user || ! $user->is_active) {
                return null;
            }

            $requestedAt = now();
            $recentRequests = PasswordResetRequest::query()
                ->where('user_id', $user->id)
                ->where('created_at', '>=', $requestedAt->copy()->subMinutes(self::EXPIRES_AFTER_MINUTES))
                ->orderBy('created_at')
                ->get();
            $lastRequest = $recentRequests->last();

            if (
                $recentRequests->count() >= self::MAX_REQUESTS
                || ($lastRequest && $lastRequest->created_at->gt($requestedAt->copy()->subSeconds(60)))
            ) {
                return null;
            }

            PasswordResetRequest::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => $requestedAt]);

            return PasswordResetRequest::query()->create([
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $code),
                'token_hash' => hash('sha256', $token),
                'channel' => 'email',
                'sent_to' => self::maskEmail($normalizedLogin),
                'attempts' => 0,
                'expires_at' => $expiresAt,
                'ip_address' => $ipAddress,
            ]);
        });

        $response = [
            'message' => self::GENERIC_MESSAGE,
            'sent_to' => self::maskEmail($normalizedLogin),
            'expires_in' => self::EXPIRES_AFTER_MINUTES * 60,
            'resend_after' => 60,
        ];

        if ($resetRequest) {
            $resetUrl = rtrim((string) config('app.url'), '/').'/reset-password?'.http_build_query([
                'token' => $token,
            ]);

            try {
                $resetRequest->user->notify(new PasswordResetCode($code, $resetUrl));
            } catch (TransportExceptionInterface $exception) {
                report($exception);
            }

            if (! app()->isProduction() && config('mail.default') === 'log') {
                $response['demo_code'] = $code;
            }
        }

        return $response;
    }

    public function verifyCode(string $login, string $code): void
    {
        $normalizedLogin = Str::lower(trim($login));
        $result = DB::transaction(function () use ($normalizedLogin, $code): array {
            $user = User::query()
                ->where('email', $normalizedLogin)
                ->lockForUpdate()
                ->first();

            if (! $user || ! $user->is_active) {
                return ['status' => 410, 'message' => 'This reset request has expired or was already used.'];
            }

            $resetRequest = PasswordResetRequest::query()
                ->where('user_id', $user->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            return $this->checkCode($resetRequest, $code);
        });

        $this->throwIfFailed($result);
    }

    public function verifyToken(string $token): void
    {
        $resetRequest = PasswordResetRequest::query()
            ->with('user')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        $this->throwIfFailed($this->checkRequestState($resetRequest));
    }

    public function reset(
        ?string $login,
        ?string $code,
        ?string $token,
        string $password,
    ): User {
        $normalizedLogin = $login === null ? null : Str::lower(trim($login));
        $result = DB::transaction(function () use ($normalizedLogin, $code, $token, $password): array {
            if ($token !== null) {
                $resetRequest = PasswordResetRequest::query()
                    ->where('token_hash', hash('sha256', $token))
                    ->lockForUpdate()
                    ->first();
                $user = $resetRequest?->user()->lockForUpdate()->first();
            } else {
                $user = User::query()
                    ->where('email', $normalizedLogin)
                    ->lockForUpdate()
                    ->first();
                $resetRequest = $user
                    ? PasswordResetRequest::query()
                        ->where('user_id', $user->id)
                        ->latest('id')
                        ->lockForUpdate()
                        ->first()
                    : null;
            }

            if (! $user || ! $user->is_active) {
                return ['status' => 410, 'message' => 'This reset request has expired or was already used.'];
            }

            if (Hash::check($password, $user->password)) {
                throw ValidationException::withMessages([
                    'password' => 'Choose a password that is different from your current password.',
                ]);
            }

            $state = $this->checkRequestState($resetRequest);
            if ($state['status'] !== 200) {
                return $state;
            }

            if ($token === null) {
                $result = $this->checkCode($resetRequest, (string) $code);
                if ($result['status'] !== 200) {
                    return $result;
                }
            }

            $resetRequest->forceFill(['used_at' => now()])->save();
            $user->forceFill([
                'password' => $password,
                'password_changed_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table'))
                    ->where('user_id', $user->id)
                    ->delete();
            }

            return ['status' => 200, 'user_id' => $user->id];
        });

        $this->throwIfFailed($result);
        $user = User::query()->findOrFail($result['user_id']);
        $user->notify(new PasswordChanged);

        return $user;
    }

    /**
     * @return array{status: int, message?: string}
     */
    private function checkCode(?PasswordResetRequest $resetRequest, string $code): array
    {
        $state = $this->checkRequestState($resetRequest);
        if ($state['status'] !== 200) {
            return $state;
        }

        if (! hash_equals($resetRequest->code_hash, hash('sha256', $code))) {
            $resetRequest->attempts++;
            $resetRequest->save();

            if ($resetRequest->attempts >= self::MAX_ATTEMPTS) {
                return ['status' => 429, 'message' => 'Too many wrong codes. Request a new one.'];
            }

            $attemptsLeft = self::MAX_ATTEMPTS - $resetRequest->attempts;

            return [
                'status' => 422,
                'message' => "That code is not correct. {$attemptsLeft} attempts left.",
            ];
        }

        return ['status' => 200];
    }

    /**
     * @return array{status: int, message?: string}
     */
    private function checkRequestState(?PasswordResetRequest $resetRequest): array
    {
        if (
            ! $resetRequest
            || $resetRequest->used_at !== null
            || $resetRequest->expires_at->isPast()
            || ! $resetRequest->user?->is_active
        ) {
            return ['status' => 410, 'message' => 'This reset request has expired or was already used.'];
        }

        if ($resetRequest->attempts >= self::MAX_ATTEMPTS) {
            return ['status' => 429, 'message' => 'Too many wrong codes. Request a new one.'];
        }

        return ['status' => 200];
    }

    private function throwIfFailed(array $result): void
    {
        if ($result['status'] !== 200) {
            throw new PasswordResetException($result['message'], $result['status']);
        }
    }

    private static function maskEmail(string $email): string
    {
        [$localPart, $domain] = explode('@', $email, 2);

        return mb_substr($localPart, 0, min(2, mb_strlen($localPart))).'••••@'.$domain;
    }
}
