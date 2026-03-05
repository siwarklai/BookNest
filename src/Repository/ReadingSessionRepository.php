<?php

namespace App\Repository;

use App\Entity\ReadingSession;
use App\Entity\User;
use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ReadingSession>
 */
class ReadingSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReadingSession::class);
    }

    public function findByUser(User $user): array
    {
        return $this->createQueryBuilder('rs')
            ->andWhere('rs.reader = :user')
            ->setParameter('user', $user)
            ->orderBy('rs.lastReadAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findFinishedByUser(User $user): array
    {
        return $this->createQueryBuilder('rs')
            ->andWhere('rs.reader = :user')
            ->andWhere('rs.finished = true')
            ->setParameter('user', $user)
            ->orderBy('rs.lastReadAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findActiveByUser(User $user): array
    {
        return $this->createQueryBuilder('rs')
            ->andWhere('rs.reader = :user')
            ->andWhere('rs.finished = false')
            ->setParameter('user', $user)
            ->orderBy('rs.lastReadAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findByUserAndBook(User $user, Product $book): ?ReadingSession
    {
        return $this->createQueryBuilder('rs')
            ->andWhere('rs.reader = :user')
            ->andWhere('rs.book = :book')
            ->setParameter('user', $user)
            ->setParameter('book', $book)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Returns genre => count map for books the user has finished
     */
    public function getUserGenreAffinity(User $user): array
    {
        $sessions = $this->findFinishedByUser($user);
        $genres = [];
        foreach ($sessions as $session) {
            $genre = $session->getBook()->getGenre();
            if ($genre) {
                $genres[$genre] = ($genres[$genre] ?? 0) + 1;
            }
        }
        arsort($genres);
        return $genres;
    }

    /**
     * Returns book IDs the user has already interacted with
     */
    public function getUserBookIds(User $user): array
    {
        return array_map(
            fn(ReadingSession $s) => $s->getBook()->getId(),
            $this->findByUser($user)
        );
    }
}
