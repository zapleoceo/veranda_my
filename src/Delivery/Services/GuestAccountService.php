<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\AddressLabelRepositoryInterface;
use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Contracts\GuestLinkRepositoryInterface;
use App\Delivery\Contracts\HiddenAddressRepositoryInterface;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\TelegramUser;
use App\Delivery\Infrastructure\InitDataValidator;

/**
 * Who the guest is: their Telegram account linked to a Poster client.
 *
 * The phone number is accepted only from Telegram itself, either as a
 * signed requestContact() result or as a contact the bot receives in its
 * webhook — and only when it is the user's OWN contact (contact.user_id ==
 * the Telegram user). A guest can't claim someone else's discount card by
 * typing their number.
 */
final class GuestAccountService
{
    public function __construct(
        private readonly GuestDirectoryInterface      $directory,
        private readonly GuestLinkRepositoryInterface $links,
        private readonly InitDataValidator            $validator,
        private readonly ?HiddenAddressRepositoryInterface $hidden = null,
        private readonly ?AddressLabelRepositoryInterface $labels = null,
    ) {}

    /**
     * Put the guest's Telegram (nick, id) into the Poster card's comment,
     * when that comment is empty or ours (see TelegramContact). Never fails
     * an order.
     */
    public function rememberTelegram(GuestProfile $profile, TelegramUser $user): void
    {
        $comment = \App\Delivery\Domain\TelegramContact::forCard($profile->comment, $user);
        if ($comment === null) return;
        try { $this->directory->update($profile->clientId, ['comment' => $comment]); } catch (\Throwable) {}
    }

    /** Remember the guest's name for a point («Дом»…); never fails an order. */
    public function rememberLabel(int $clientId, ?float $lat, ?float $lng, string $label): void
    {
        if ($this->labels === null || $label === '' || $lat === null || $lng === null) return;
        try { $this->labels->save($clientId, $lat, $lng, $label); } catch (\Throwable) {}
    }

    public function profile(TelegramUser $user): ?GuestProfile
    {
        $clientId = $this->links->clientIdFor($user->id);
        if ($clientId === null) return null;
        $profile = $this->directory->get($clientId);
        if ($profile === null) {
            // The card was deleted in Poster: forget the link, the guest logs in again.
            $this->links->unlink($user->id);
            return null;
        }
        return $this->visible($profile);
    }

    /** The Poster card behind an order (name for the cashier); null if gone. */
    public function card(int $clientId): ?GuestProfile
    {
        try { return $this->directory->get($clientId); }
        catch (\Throwable) { return null; }
    }

    /** Removes a saved address from the guest's list (Poster keeps it; we hide it). */
    public function removeAddress(TelegramUser $user, int $addressId): GuestProfile
    {
        $profile = $this->profile($user) ?? throw new OrderAppError('login_required', 401);
        if ($this->hidden === null) throw new OrderAppError('unavailable', 503);
        if ($profile->address($addressId) === null) throw new OrderAppError('address_unknown', 404);
        $this->hidden->hide($profile->clientId, $addressId);
        return $profile->withoutAddresses([$addressId]);
    }

    private function visible(GuestProfile $p): GuestProfile
    {
        if ($this->hidden !== null) {
            try { $p = $p->withoutAddresses($this->hidden->hiddenFor($p->clientId)); } catch (\Throwable) {}
        }
        if ($this->labels !== null) {
            $repo = $this->labels;
            try { $p = $p->withAddressLabels($repo->labelsFor($p->clientId), [$repo, 'key']); } catch (\Throwable) {}
        }
        return $p;
    }

    /** Login from the Mini App with a signed requestContact() result. */
    public function linkWithSignedContact(TelegramUser $user, string $signedContact): GuestProfile
    {
        $contact = $this->validator->contact($signedContact);
        if ($contact === null) throw new OrderAppError('contact_invalid', 403);
        if ($contact['user_id'] !== $user->id) throw new OrderAppError('contact_not_own', 403);
        return $this->linkPhone($user, $contact['phone'], $contact['first_name'], $contact['last_name']);
    }

    /**
     * Login fallback: the guest shared the contact in the bot chat. The
     * webhook itself is authenticated by Telegram's secret header.
     */
    public function linkFromBot(array $from, array $contact): ?GuestProfile
    {
        $fromId = (int)($from['id'] ?? 0);
        if ($fromId <= 0 || (int)($contact['user_id'] ?? 0) !== $fromId) return null;
        $phone = preg_replace('/\D+/', '', (string)($contact['phone_number'] ?? '')) ?? '';
        if (strlen($phone) < 8) return null;
        $user = TelegramUser::fromArray($from);
        return $this->linkPhone(
            $user,
            $phone,
            trim((string)($contact['first_name'] ?? '')),
            trim((string)($contact['last_name'] ?? '')),
        );
    }

    /**
     * @param array{name?:mixed,email?:mixed,birthday?:mixed} $input
     */
    public function update(TelegramUser $user, array $input): GuestProfile
    {
        $profile = $this->profile($user) ?? throw new OrderAppError('login_required', 401);

        $fields = [];
        if (array_key_exists('name', $input)) {
            $name = trim(preg_replace('/\s+/u', ' ', (string)$input['name']) ?? '');
            $len = mb_strlen($name);
            if ($len < 1 || $len > 60) throw new OrderAppError('name_invalid');
            $fields['name'] = $name;
        }
        if (array_key_exists('email', $input)) {
            $email = trim((string)$input['email']);
            if ($email !== '' && (strlen($email) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                throw new OrderAppError('email_invalid');
            }
            $fields['email'] = $email;
        }
        if (array_key_exists('birthday', $input)) {
            $fields['birthday'] = self::birthday((string)$input['birthday']);
        }
        if (!$fields) return $profile;

        $this->directory->update($profile->clientId, $fields);
        return $this->visible($this->directory->get($profile->clientId) ?? $profile);
    }

    private function linkPhone(TelegramUser $user, string $phone, string $first, string $last): GuestProfile
    {
        $profile = $this->directory->findByPhone($phone);
        if ($profile === null) {
            try {
                $id = $this->directory->create(
                    $first !== '' ? $first : $user->firstName,
                    $first !== '' ? $last : $user->lastName,
                    $phone,
                );
            } catch (\Throwable $e) {
                // Poster «37: Double-check the phone number»: tell the guest, not «internal».
                if (str_contains($e->getMessage(), 'Error: 37')) throw new OrderAppError('phone_rejected', 422, $e);
                throw $e;
            }
            $profile = $this->directory->get($id)
                ?? throw new OrderAppError('poster_unavailable', 502);
        }
        $this->links->link($user->id, $profile->clientId);
        return $this->visible($profile);
    }

    /** '' clears the date; otherwise a real past date after 1900 in Y-m-d. */
    private static function birthday(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($d === false || $d->format('Y-m-d') !== $raw || $d->format('Y') < '1900' || $d > new \DateTimeImmutable('today')) {
            throw new OrderAppError('birthday_invalid');
        }
        return $raw;
    }
}
