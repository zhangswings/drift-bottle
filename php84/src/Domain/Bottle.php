<?php

declare(strict_types=1);

namespace DriftBottle\Domain;

final readonly class Bottle
{
    public const int MAX_CONTENT_CHARS = 120;

    public function __construct(
        public int $id,
        public int $senderId,
        public int $sendTime,
        public string $content,
        public bool $needsFallback = false,
    ) {}

    public static function validateContent(string $content): ?string
    {
        $len = mb_strlen($content, 'UTF-8');
        if ($len < 1) {
            return 'content must not be empty';
        }
        if ($len > self::MAX_CONTENT_CHARS) {
            return 'content exceeds 120 characters';
        }
        return null;
    }

    /**
     * @return array{id: int, senderId: int, sendTime: int, content: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'senderId' => $this->senderId,
            'sendTime' => $this->sendTime,
            'content' => $this->content,
        ];
    }
}
