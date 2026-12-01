<?php

declare(strict_types=1);

namespace App\DTO\Input\User;

use App\Enum\User\BlocklistEntryKind;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final readonly class BlocklistEntryCreate
{
    private const string LOCAL_PART_REGEX = '/^(?=.{1,64}$)(?:\*|[A-Za-z0-9*](?:[A-Za-z0-9*_%+-]{0,62}[A-Za-z0-9*])?)(?:\.(?:\*|[A-Za-z0-9*](?:[A-Za-z0-9*_%+-]{0,62}[A-Za-z0-9*])?))*$/';
    private const string DOMAIN_PART_REGEX = '/^(?=.{1,253}$)(?:[A-Za-z0-9*](?:[A-Za-z0-9*-]{0,61}[A-Za-z0-9*])?\.)+(?:\*|[A-Za-z0-9*][A-Za-z0-9*-]{0,61}[A-Za-z0-9*])$/';
    private const string UNIVERSAL_DOMAIN_PATTERN_REGEX = '/^[*.]+$/';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[Assert\Callback([self::class, 'validatePattern'])]
        public ?string $pattern = null,
        // Left out, the pattern decides: only a sender pattern has an "@".
        public ?BlocklistEntryKind $kind = null,
    ) {}

    #[Assert\Callback]
    public function validateKind(ExecutionContextInterface $context): void
    {
        if (null === $this->kind || null === $this->pattern) {
            return;
        }

        $hasAt = str_contains($this->pattern, '@');
        if (BlocklistEntryKind::SENDER === $this->kind && !$hasAt) {
            $context->buildViolation('A sender pattern needs an "@", for example *@reporter.example. To block reports about a domain, add a domain entry.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }

        if (BlocklistEntryKind::DOMAIN === $this->kind && $hasAt) {
            $context->buildViolation('A domain pattern has no "@", for example example.com. To block a sender, add a sender entry.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }
    }

    public static function validatePattern(mixed $value, ExecutionContextInterface $context, mixed $payload): void
    {
        if (null === $value) {
            return;
        }

        if (!is_string($value)) {
            throw new UnexpectedTypeException($value, 'string');
        }

        $pattern = trim($value);
        if ('' === $pattern) {
            $context->buildViolation('Pattern must not be empty.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        if (1 === preg_match('/\s/', $pattern)) {
            $context->buildViolation('Pattern must not contain whitespace.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }

        if (str_contains($pattern, ',')) {
            $context->buildViolation('Pattern must not contain a comma.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        // Without an "@" the pattern names the domain a report is about.
        if (!str_contains($pattern, '@')) {
            self::validateDomainPattern($pattern, $context);

            return;
        }

        if (1 !== substr_count($pattern, '@')) {
            $context->buildViolation('Pattern must contain exactly one "@" character.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        [$local, $domain] = explode('@', $pattern, 2);
        if ('' === $local || '' === $domain) {
            $context->buildViolation('Pattern must contain non-empty local and domain parts.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        if (1 !== preg_match(self::LOCAL_PART_REGEX, $local)) {
            $context->buildViolation('Pattern local part is invalid.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        if (1 !== preg_match(self::DOMAIN_PART_REGEX, $domain)) {
            $context->buildViolation('Pattern domain part is invalid.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        if (self::isUniversalPattern($local, $domain)) {
            $context->buildViolation('Pattern must not match all email addresses.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }

        if (1 !== preg_match('/^[\x21-\x7E]+$/', $pattern)) {
            $context->buildViolation('Pattern must contain only ASCII printable characters.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }
    }

    private static function validateDomainPattern(string $pattern, ExecutionContextInterface $context): void
    {
        if (1 !== preg_match(self::DOMAIN_PART_REGEX, $pattern)) {
            $context->buildViolation('Pattern domain is invalid.')
                ->atPath('pattern')
                ->addViolation()
            ;

            return;
        }

        if (1 === preg_match(self::UNIVERSAL_DOMAIN_PATTERN_REGEX, $pattern)) {
            $context->buildViolation('Pattern must not match all domains.')
                ->atPath('pattern')
                ->addViolation()
            ;
        }
    }

    private static function isUniversalPattern(string $local, string $domain): bool
    {
        return 1 === preg_match('/^\*+$/', $local)
            && 1 === preg_match(self::UNIVERSAL_DOMAIN_PATTERN_REGEX, $domain);
    }
}
