<?php

namespace OrangeHRM\Attendance\Api;

use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Admin\Traits\Service\UserServiceTrait;
use OpenApi\Annotations as OA;

/**
 * @OA\Post(
 *     path="/api/v2/attendance/recognize",
 *     tags={"Attendance"},
 *     summary="Recognize face for the current user",
 *     @OA\RequestBody(
 *         @OA\JsonContent(
 *             @OA\Property(property="faceImage", type="string", description="Base64-encoded PNG image")
 *         )
 *     ),
 *     @OA\Response(response="200", description="Success")
 * )
 */
class RecognizeFaceAPI extends Endpoint implements \OrangeHRM\Core\Api\V2\CollectionEndpoint
{
    use AuthUserTrait;
    use UserServiceTrait;
    use \OrangeHRM\Core\Traits\LoggerTrait;

    public const PARAM_FACE_IMAGE = 'faceImage';

    /**
     * Normalize base64 content by removing data URL prefix and whitespace
     * @param string|null $b64
     * @return string
     */
    private function normalizeBase64(?string $b64): string
    {
        if (is_null($b64) || $b64 === '') {
            return '';
        }
        // strip data URL prefix if present
        if (strpos($b64, 'base64,') !== false) {
            $b64 = substr($b64, strpos($b64, 'base64,') + 7);
        }
        // remove any whitespace/newlines
        $b64 = preg_replace('/\s+/', '', $b64);
        return $b64;
    }

    /**
     * CollectionEndpoint::getAll - not implemented for this action
     * @return \OrangeHRM\Core\Api\V2\EndpointResult
     * @throws \OrangeHRM\Core\Api\V2\Exception\NotImplementedException
     */
    public function getAll(): \OrangeHRM\Core\Api\V2\EndpointResult
    {
        throw new \OrangeHRM\Core\Api\V2\Exception\NotImplementedException();
    }

    /**
     * No validation rules for getAll
     */
    public function getValidationRuleForGetAll(): \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection
    {
        return new \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection();
    }

    /**
     * Create action - performs recognition
     * @return EndpointResourceResult
     */
    public function create(): EndpointResourceResult
    {
        $faceImage = $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAM_FACE_IMAGE);
        $userId = $this->getAuthUser()->getUserId();
        $user = $this->getUserService()->getSystemUser($userId);

        $storedFace = $user ? $user->getFaceImage() : null;

        // If there's no registered face for the user, indicate reason
        if (empty($storedFace)) {
            // provide some minimal debug info to help diagnose registration issues
            $normalizedPosted = $this->normalizeBase64($faceImage);
            return new EndpointResourceResult(ArrayModel::class, [
                'matched' => false,
                'reason' => 'not_registered',
                'posted_len' => strlen($normalizedPosted),
                'posted_md5' => $normalizedPosted !== '' ? md5($normalizedPosted) : ''
            ]);
        }

        // Simple exact-match check (placeholder). Normalize and compare md5s.
        $normalizedPosted = $this->normalizeBase64($faceImage);
        $normalizedStored = $this->normalizeBase64($storedFace);

        // Log md5 and lengths to help debug mismatches (safe — no raw image logged).
        try {
            // use WARNING so it appears in default log levels when not in debug
            $this->getLogger()->warning(sprintf('face-recognize: posted_len=%d, stored_len=%d, posted_md5=%s, stored_md5=%s', strlen($normalizedPosted), strlen($normalizedStored), md5($normalizedPosted), md5($normalizedStored)));
        } catch (\Throwable $e) {
            // ignore logging errors
        }

        // First attempt exact byte-match
        $matched = false;
        if ($normalizedPosted !== '' && $normalizedStored !== '') {
            if (md5($normalizedPosted) === md5($normalizedStored)) {
                $matched = true;
                $matchMethod = 'md5';
            } else {
                $matchMethod = 'none';
            }
        } else {
            $matchMethod = 'none';
        }

        // If exact match failed, try a lightweight perceptual hash comparison (average hash / aHash)
        $posted_phash = null;
        $stored_phash = null;
        $phash_distance = null;
        if (!$matched && $normalizedPosted !== '' && $normalizedStored !== '') {
            try {
                $posted_phash = $this->imageHashFromBase64($normalizedPosted);
                $stored_phash = $this->imageHashFromBase64($normalizedStored);
                if ($posted_phash !== null && $stored_phash !== null) {
                    $phash_distance = $this->hammingDistanceHex($posted_phash, $stored_phash);
                    // Accept match if hamming distance is small (tweakable threshold)
                    if ($phash_distance !== null && $phash_distance <= 12) {
                        $matched = true;
                        $matchMethod = 'phash';
                    }
                }
            } catch (\Throwable $e) {
                // if GD not available or any error, ignore and keep matched=false
                $this->getLogger()->warning('face-recognize: phash computation failed: ' . $e->getMessage());
            }
        }

        // Return debug metadata (md5/lengths/phash) along with match result for diagnosis. Remove later.
        return new EndpointResourceResult(ArrayModel::class, [
            'matched' => $matched,
            'match_method' => $matchMethod,
            'posted_len' => strlen($normalizedPosted),
            'stored_len' => strlen($normalizedStored),
            'posted_md5' => $normalizedPosted !== '' ? md5($normalizedPosted) : '',
            'stored_md5' => $normalizedStored !== '' ? md5($normalizedStored) : '',
            'posted_phash' => $posted_phash,
            'stored_phash' => $stored_phash,
            'phash_distance' => $phash_distance
        ]);
    }

    /**
     * Compute a simple average hash (aHash) for a base64 PNG image.
     * Returns a 16-character hex string (64-bit) or null on failure.
     * @param string $base64
     * @return string|null
     */
    private function imageHashFromBase64(string $base64): ?string
    {
        $data = base64_decode($base64);
        if ($data === false) {
            return null;
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            return null;
        }
        // scale to 8x8
        $small = imagecreatetruecolor(8, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 8, 8, imagesx($img), imagesy($img));

        $total = 0;
        $pixels = [];
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $gray = (int)round(($r + $g + $b) / 3);
                $pixels[] = $gray;
                $total += $gray;
            }
        }
        $avg = $total / 64;
        $bin = '';
        foreach ($pixels as $p) {
            $bin .= ($p >= $avg) ? '1' : '0';
        }
        // convert binary string to hex
        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $nibble = bindec(substr($bin, $i, 4));
            $hex .= dechex($nibble);
        }
        imagedestroy($small);
        imagedestroy($img);
        return $hex;
    }

    /**
     * Hamming distance between two hex string hashes (64-bit aHash in hex)
     * Returns integer distance or null on failure
     * @param string|null $h1
     * @param string|null $h2
     * @return int|null
     */
    private function hammingDistanceHex(?string $h1, ?string $h2): ?int
    {
        if (is_null($h1) || is_null($h2)) {
            return null;
        }
        $b1 = @hex2bin($h1);
        $b2 = @hex2bin($h2);
        if ($b1 === false || $b2 === false || strlen($b1) !== strlen($b2)) {
            return null;
        }
        $dist = 0;
        for ($i = 0; $i < strlen($b1); $i++) {
            $xor = ord($b1[$i]) ^ ord($b2[$i]);
            $dist += substr_count(decbin($xor), '1');
        }
        return $dist;
    }

    /**
     * Validation rules for create - require faceImage string in the request body
     */
    public function getValidationRuleForCreate(): \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection
    {
        $paramRules = new \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection(
            $this->getValidationDecorator()->requiredParamRule(
                new \OrangeHRM\Core\Api\V2\Validator\ParamRule(
                    self::PARAM_FACE_IMAGE,
                    new \OrangeHRM\Core\Api\V2\Validator\Rule(\OrangeHRM\Core\Api\V2\Validator\Rules::STRING_TYPE)
                )
            )
        );
        // Allow extra parameters (e.g., route defaults like `id`) to be present without failing validation
        $paramRules->setStrict(false);
        return $paramRules;
    }

    /**
     * Delete action - not implemented
     */
    public function delete(): \OrangeHRM\Core\Api\V2\EndpointResult
    {
        throw new \OrangeHRM\Core\Api\V2\Exception\NotImplementedException();
    }

    /**
     * No validation rules for delete
     */
    public function getValidationRuleForDelete(): \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection
    {
        return new \OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection();
    }
}
