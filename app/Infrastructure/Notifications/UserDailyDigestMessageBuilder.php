<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications;

use App\Application\Notifications\DailyDigest;
use App\Application\Notifications\DailyDigestGroup;
use DateTimeInterface;

/** Renders the WhatsApp text shared by daily delivery and its admin preview. */
final class UserDailyDigestMessageBuilder
{
    private const WEEKDAYS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    public function build(
        string $companyName,
        string $name,
        DailyDigest $digest,
        bool $pilotEnabled,
        bool $realPhoneValid,
        string $notificationsUrl,
        DateTimeInterface $now,
    ): string {
        $displayName = trim($name);
        $firstName = $this->firstName($displayName);
        $topics = $digest->topicCount();
        $greeting = $this->greeting($firstName, $topics);

        $blocks = [];
        foreach ($digest->groups() as $group) {
            $blocks[] = $this->renderGroup($group);
        }

        $header = '*' . ($companyName !== '' ? $companyName : 'Empresa')
            . ' · ' . self::WEEKDAYS[(int) $now->format('w')] . ' ' . $now->format('d/m') . '*';

        $body = implode("\n\n", [
            $header . "\n" . $greeting,
            ...$blocks,
            'Ver todo: ' . $notificationsUrl,
        ]);

        $pilotHeader = $pilotEnabled
            ? "🧪 *PRUEBA CONTROLADA · NO ENVIADO AL DESTINATARIO REAL*\n"
                . '*Destinatario previsto:* ' . ($displayName === '' ? 'Usuario del sistema' : $displayName) . "\n"
                . '*Teléfono real:* ' . ($realPhoneValid ? 'configurado' : 'no válido o no cargado') . "\n\n"
            : '';

        return $pilotHeader . $body;
    }

    private function greeting(string $firstName, int $topics): string
    {
        $text = $topics > 0
            ? 'hay ' . $topics . ' tema' . ($topics === 1 ? '' : 's') . ' para resolver:'
            : 'faltan cargar km:';

        return $firstName === '' ? 'Hola, ' . $text : $firstName . ', ' . $text;
    }

    private function firstName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return '';
        }
        $first = trim((string) preg_replace('/\s+.*/u', '', $trimmed));
        if (str_contains($first, '.')) {
            $part = explode('.', $first, 2)[0];
            if ($part !== '') {
                $first = mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($part, 1, null, 'UTF-8');
            }
        }
        return $first;
    }

    private function renderGroup(DailyDigestGroup $group): string
    {
        $items = $group->items();
        if ($group->isInline()) {
            $subjects = array_map(
                static fn ($item): string => $item->subject(),
                array_slice($items, 0, 5),
            );
            $line = $group->header() . ' ' . implode(', ', $subjects);
            $extra = count($items) - count($subjects);
            return $extra > 0 ? $line . ' y ' . $extra . ' más' : $line;
        }

        $lines = [$group->header()];
        foreach (array_slice($items, 0, 5) as $item) {
            $detail = trim((string) preg_replace('/\s+/u', ' ', $item->detail()));
            $lines[] = '• ' . $item->subject() . ($detail === '' ? '' : ': ' . $detail);
        }
        $extra = count($items) - 5;
        if ($extra > 0) {
            $lines[] = '• y ' . $extra . ' más';
        }
        return implode("\n", $lines);
    }
}
