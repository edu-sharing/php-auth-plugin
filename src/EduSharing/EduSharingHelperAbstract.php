<?php declare(strict_types=1);

namespace EduSharingApiClient;

use Exception;

/**
 * Class EduSharingHelperAbstract
 *
 * @author Torsten Simon  <simon@edu-sharing.net>
 */
abstract class EduSharingHelperAbstract
{
    public EduSharingHelperBase $base;

    /**
     * EduSharingHelperAbstract constructor
     *
     * @param EduSharingHelperBase $base
     */
    public function __construct(EduSharingHelperBase $base) {
        $this->base = $base;
    }

    /**
     * Function getRESTAuthenticationHeader
     *
     * Generates the header to use for a given ticket to authenticate with any edu-sharing api endpoint
     * @param string $ticket
     * The ticket, obtained by @getTicketForUser
     * @return string
     */
    public function getRESTAuthenticationHeader(string $ticket): string {
        return 'Authorization: EDU-TICKET ' . $ticket;
    }

    /**
     * Function getSignatureHeaders
     *
     * @param string $signString
     * @param string $accept
     * @param string $contentType
     * @param string|null $userId
     * Optional user id. If given, it is sent as X-Edu-User-Id header and appended to the signed payload
     * as "<appId><signString><ts>;user=<userId>"
     * @return string[]
     * @throws Exception
     */
    protected function getSignatureHeaders(string $signString, string $accept = 'application/json', string $contentType = 'application/json', ?string $userId = null): array {
        $ts        = time() * 1000;
        $toSign    = $this->base->appId . $signString . $ts;
        if ($userId !== null) {
            // the repository only applies the user's permissions (e.g. for restricted objects) if the user is signed as well
            $toSign .= ';user=' . $userId;
        }
        $signature = $this->sign(toSign: $toSign);
        $headers   = [
            'Accept: ' . $accept,
            'Content-Type: ' . $contentType,
            'X-Edu-App-Id: ' . $this->base->appId,
            'X-Edu-App-Signed: ' . $toSign,
            'X-Edu-App-Sig: ' . $signature,
            'X-Edu-App-Ts: ' . $ts,
            'X-Edu-App-SignedAlg: ' . $this->base->signatureHandler->getAlgorithm()
        ];
        if ($userId !== null) {
            $headers[] = 'X-Edu-User-Id: ' . $userId;
        }
        return $headers;
    }

    /**
     * Function sign
     *
     * @param string $toSign
     * @return string
     * @throws Exception
     */
    protected function sign(string $toSign): string {
        return $this->base->sign($toSign);
    }
}
