<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Ce que l'application retient d'un visiteur d'une page publique (lot
 * 3.7-B1) : le moins possible.
 *
 *  - l'adresse IP est tronquée (dernier nombre d'une adresse IPv4 ; fin d'une
 *    adresse IPv6) : elle ne désigne plus une personne ;
 *  - le navigateur est résumé en deux mots (« Chrome, Windows ») ;
 *  - les robots connus sont repérés : les messageries ouvrent les liens toutes
 *    seules pour les analyser, et ces visites ne sont pas des consultations.
 */
final class VisiteurPublic
{
    private const ROBOTS = '/bot\b|bot\/|crawl|spider|slurp|preview|scanner|safelinks|proofpoint|mimecast|barracuda|urldefense'
        . '|curl\/|wget|python|java\/|go-http|okhttp|libwww|headless|phantom|facebookexternalhit|whatsapp|telegram|slack|discord|skype'
        . '|googleimageproxy|feedfetcher|monitor|pingdom|uptime/i';

    /**
     * @param Request $request
     * @return bool Vrai si la visite vient probablement d'un robot.
     */
    public static function robot(Request $request): bool
    {
        $agent = trim((string) $request->userAgent());

        return $request->isMethod('HEAD') || $agent === '' || preg_match(self::ROBOTS, $agent) === 1;
    }

    /**
     * @param string|null $ip
     * @return string|null L'adresse tronquée : « 203.0.113.0 » ou « 2001:db8:abcd:: ».
     */
    public static function ipReduite(?string $ip): ?string
    {
        $binaire = $ip === null ? false : @inet_pton($ip);
        if ($binaire === false) {
            return null;
        }

        // IPv4 : les trois premiers nombres. IPv6 : les 48 premiers bits.
        $garde = strlen($binaire) === 4 ? 3 : 6;
        $reduite = inet_ntop(substr($binaire, 0, $garde) . str_repeat("\0", strlen($binaire) - $garde));

        return $reduite === false ? null : $reduite;
    }

    /**
     * @param string|null $agent En-tête « User-Agent ».
     * @return string « Chrome, Windows », « Robot », « Autre »...
     */
    public static function agent(?string $agent): string
    {
        $agent = trim((string) $agent);
        if ($agent === '' || preg_match(self::ROBOTS, $agent) === 1) {
            return 'Robot';
        }

        $navigateur = match (true) {
            str_contains($agent, 'Edg') => 'Edge',
            str_contains($agent, 'OPR') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox') => 'Firefox',
            str_contains($agent, 'Chrome') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'Safari') => 'Safari',
            default => null,
        };
        $systeme = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') || str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        $resume = implode(', ', array_filter([$navigateur, $systeme]));

        return $resume === '' ? 'Autre' : $resume;
    }
}
