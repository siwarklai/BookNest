<?php

namespace App\Repository;

use App\Entity\Product;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    // ------------------------------------------------------------------ //
    //  Admin KPI queries                                                  //
    // ------------------------------------------------------------------ //

    public function getTopRatedBooks(int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image,
                    AVG(rs.rating) as avg_rating, COUNT(rs.id) as rating_count
             FROM App\Entity\Product p
             JOIN p.readingSessions rs
             WHERE rs.rating IS NOT NULL
             GROUP BY p.id, p.name, p.author, p.image
             HAVING COUNT(rs.id) >= 1
             ORDER BY avg_rating DESC'
        )
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getLeastRatedBooks(int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image,
                    AVG(rs.rating) as avg_rating, COUNT(rs.id) as rating_count
             FROM App\Entity\Product p
             JOIN p.readingSessions rs
             WHERE rs.rating IS NOT NULL
             GROUP BY p.id, p.name, p.author, p.image
             HAVING COUNT(rs.id) >= 1
             ORDER BY avg_rating ASC'
        )
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getGenreReadStats(int $limit = 8): array
    {
        return $this->getEntityManager()->createQuery(
            "SELECT p.genre, COUNT(rs.id) as read_count
             FROM App\Entity\ReadingSession rs
             JOIN rs.book p
             WHERE p.genre IS NOT NULL AND p.genre != ''
             GROUP BY p.genre
             ORDER BY read_count DESC"
        )
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getLowStockBooks(int $threshold = 5): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.stock <= :threshold')
            ->andWhere('p.stock > 0')
            ->setParameter('threshold', $threshold)
            ->orderBy('p.stock', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
    }

    public function getOutOfStockCount(): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.stock = 0')
            ->getQuery()
            ->getSingleScalarResult();
    }

    // ------------------------------------------------------------------ //
    //  Supplier-scoped queries                                            //
    // ------------------------------------------------------------------ //

    public function countBySupplier(User $supplier): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.supplier = :supplier')
            ->setParameter('supplier', $supplier)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getTopRatedBooksBySupplier(User $supplier, int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image,
                    AVG(rs.rating) as avg_rating, COUNT(rs.id) as rating_count
             FROM App\Entity\Product p
             JOIN p.readingSessions rs
             WHERE rs.rating IS NOT NULL AND p.supplier = :supplier
             GROUP BY p.id, p.name, p.author, p.image
             HAVING COUNT(rs.id) >= 1
             ORDER BY avg_rating DESC'
        )
        ->setParameter('supplier', $supplier)
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getLeastRatedBooksBySupplier(User $supplier, int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image,
                    AVG(rs.rating) as avg_rating, COUNT(rs.id) as rating_count
             FROM App\Entity\Product p
             JOIN p.readingSessions rs
             WHERE rs.rating IS NOT NULL AND p.supplier = :supplier
             GROUP BY p.id, p.name, p.author, p.image
             HAVING COUNT(rs.id) >= 1
             ORDER BY avg_rating ASC'
        )
        ->setParameter('supplier', $supplier)
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getGenreReadStatsBySupplier(User $supplier, int $limit = 8): array
    {
        return $this->getEntityManager()->createQuery(
            "SELECT p.genre, COUNT(rs.id) as read_count
             FROM App\Entity\ReadingSession rs
             JOIN rs.book p
             WHERE p.genre IS NOT NULL AND p.genre != '' AND p.supplier = :supplier
             GROUP BY p.genre
             ORDER BY read_count DESC"
        )
        ->setParameter('supplier', $supplier)
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    public function getLowStockBooksBySupplier(User $supplier, int $threshold = 5): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.supplier = :supplier')
            ->andWhere('p.stock <= :threshold')
            ->andWhere('p.stock > 0')
            ->setParameter('supplier', $supplier)
            ->setParameter('threshold', $threshold)
            ->orderBy('p.stock', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
    }

    public function getOutOfStockCountBySupplier(User $supplier): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.supplier = :supplier')
            ->andWhere('p.stock = 0')
            ->setParameter('supplier', $supplier)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
