<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Internal;

/**
 * Validates a PII dictionary map (`[LABEL_N]` placeholder => original value)
 * against the canonical upstream limits.
 *
 * This class is not part of the public SDK contract. Error messages are
 * generic on purpose: they never embed a placeholder value (original PII).
 */
final class DictionaryValidator
{
    public const MAX_ENTRIES = 10000;

    public const MAX_VALUE_RUNES = 4096;

    public const MAX_AGGREGATE_RUNES = 1048576;

    private const PATTERN = '/^\[(AGE|AMOUNT|BUILDINGNUM|CATASTO|CF|CITY|CREDITCARDNUMBER|DATE|DOCID|EMAIL|FULLNAME|GENDER|IBAN|ID_DOC|IPADDR|ORG|PIVA|PROVINCE|STREET|TARGA|TELEPHONENUM|TIME|URL|ZIPCODE)_[1-9][0-9]{0,8}\]$/D';

    /**
     * @param  array<mixed, mixed>  $value
     * @return array<string, string>
     */
    public static function validate(#[\SensitiveParameter] array $value, string $context): array
    {
        if ($value !== [] && array_is_list($value)) {
            throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" must be an object.', $context));
        }

        if (count($value) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" exceeds the maximum number of entries.', $context));
        }

        $result = [];
        $aggregate = 0;
        $identities = [];

        foreach ($value as $key => $item) {
            if (! is_string($key) || preg_match(self::PATTERN, $key) !== 1) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" contains an invalid placeholder key.', $context));
            }

            if (! is_string($item)) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" must map placeholders to strings.', $context));
            }

            $length = mb_strlen($item, 'UTF-8');

            if ($length < 1 || $length > self::MAX_VALUE_RUNES) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" contains an invalid value length.', $context));
            }

            if (preg_match('/\S/u', $item) !== 1) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" contains a blank value.', $context));
            }

            $aggregate += $length;

            if ($aggregate > self::MAX_AGGREGATE_RUNES) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" exceeds the aggregate value limit.', $context));
            }

            $identity = self::normalize($item);

            if (isset($identities[$identity]) && $identities[$identity] !== $key) {
                throw new \InvalidArgumentException(sprintf('%s payload field "dictionary" contains a conflicting value.', $context));
            }

            $identities[$identity] = $key;
            $result[$key] = $item;
        }

        return $result;
    }

    private static function normalize(#[\SensitiveParameter] string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtolower($collapsed ?? trim($value), 'UTF-8');
    }
}
