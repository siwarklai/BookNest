<?php

namespace App\Entity;

use App\Repository\ReadingSessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ReadingSessionRepository::class)]
class ReadingSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'readingSessions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $reader = null;

    #[ORM\ManyToOne(inversedBy: 'readingSessions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Product $book = null;

    #[ORM\Column]
    private int $pagesRead = 0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $completionPercent = 0.0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $startedAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $lastReadAt;

    #[ORM\Column]
    private bool $finished = false;

    #[ORM\Column(nullable: true)]
    private ?int $rating = null; // 1-5 star rating after finishing

    public function __construct()
    {
        $this->startedAt = new \DateTime();
        $this->lastReadAt = new \DateTime();
    }

    public function getId(): ?int { return $this->id; }

    public function getReader(): ?User { return $this->reader; }

    public function setReader(?User $reader): static
    {
        $this->reader = $reader;
        return $this;
    }

    public function getBook(): ?Product { return $this->book; }

    public function setBook(?Product $book): static
    {
        $this->book = $book;
        return $this;
    }

    public function getPagesRead(): int { return $this->pagesRead; }

    public function setPagesRead(int $pagesRead): static
    {
        $this->pagesRead = $pagesRead;
        $this->lastReadAt = new \DateTime();

        if ($this->book && $this->book->getPageCount() > 0) {
            $this->completionPercent = min(100.0, ($pagesRead / $this->book->getPageCount()) * 100);
        }

        if ($this->completionPercent >= 100) {
            $this->finished = true;
        } else {
            // Allow un-finishing if user corrects page count downward
            $this->finished = false;
        }

        return $this;
    }

    public function getCompletionPercent(): float { return $this->completionPercent; }

    public function getStartedAt(): \DateTimeInterface { return $this->startedAt; }

    public function getLastReadAt(): \DateTimeInterface { return $this->lastReadAt; }

    public function isFinished(): bool { return $this->finished; }

    public function setFinished(bool $finished): static
    {
        $this->finished = $finished;
        if ($finished) {
            $this->completionPercent = 100.0;
            $this->lastReadAt = new \DateTime();
        }
        return $this;
    }

    public function getRating(): ?int { return $this->rating; }

    public function setRating(?int $rating): static
    {
        $this->rating = $rating !== null ? max(1, min(5, $rating)) : null;
        return $this;
    }
}
