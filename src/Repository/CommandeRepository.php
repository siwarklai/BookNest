<?php

namespace App\Repository;

use App\Entity\Commande;
use App\Entity\User;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Commande>
 */
class CommandeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Commande::class);
    }

    /**
     * Find all orders that contain at least one book added by the given supplier user.
     */
    public function findBySupplier(User $supplier): array
    {
        return $this->createQueryBuilder('c')
            ->join('c.commandeItems', 'ci')
            ->join('ci.product', 'p')
            ->andWhere('p.supplier = :supplier')
            ->setParameter('supplier', $supplier)
            ->orderBy('c.createdAt', 'DESC')
            ->distinct()
            ->getQuery()
            ->getResult();
    }

    // ------------------------------------------------------------------ //
    //  Admin KPI queries                                                  //
    // ------------------------------------------------------------------ //

    public function getRevenue(\DateTimeInterface $from, \DateTimeInterface $to): float
    {
        $result = $this->createQueryBuilder('c')
            ->select('SUM(c.totalAmount)')
            ->andWhere('c.createdAt >= :from')
            ->andWhere('c.createdAt < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getSingleScalarResult();
        return (float) ($result ?? 0.0);
    }

    public function getOrderCount(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.createdAt >= :from')
            ->andWhere('c.createdAt < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getPendingCount(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.status = :status')
            ->setParameter('status', 'pending')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getStatusBreakdown(): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('c.status, COUNT(c.id) as cnt')
            ->groupBy('c.status')
            ->getQuery()
            ->getArrayResult();
        $out = [];
        foreach ($rows as $r) {
            $out[$r['status']] = (int) $r['cnt'];
        }
        return $out;
    }

    public function getRevenueByMonth(int $months = 6): array
    {
        $result = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $from = (new \DateTime("first day of -$i month"))->setTime(0, 0, 0);
            $to   = (new \DateTime("first day of -" . ($i - 1) . " month"))->setTime(0, 0, 0);
            if ($i === 0) {
                $to = (new \DateTime('first day of next month'))->setTime(0, 0, 0);
            }
            $result[] = [
                'label'   => $from->format('M Y'),
                'revenue' => $this->getRevenue($from, $to),
            ];
        }
        return $result;
    }

    public function getAverageOrderValue(\DateTimeInterface $from, \DateTimeInterface $to): float
    {
        $count = $this->getOrderCount($from, $to);
        if ($count === 0) return 0.0;
        return round($this->getRevenue($from, $to) / $count, 2);
    }

    public function getBestSellingBooks(int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image, SUM(ci.quantity) as total_sold
             FROM App\Entity\CommandeItem ci
             JOIN ci.product p
             GROUP BY p.id, p.name, p.author, p.image
             ORDER BY total_sold DESC'
        )
        ->setMaxResults($limit)
        ->getArrayResult();
    }

    // ------------------------------------------------------------------ //
    //  Supplier-scoped KPI queries (items for this supplier's books only) //
    // ------------------------------------------------------------------ //

    public function getRevenueBySupplier(User $supplier, DateTimeInterface $from, DateTimeInterface $to): float
    {
        $result = $this->getEntityManager()->createQuery(
            'SELECT SUM(ci.quantity * ci.unitPrice)
             FROM App\Entity\CommandeItem ci
             JOIN ci.product p
             JOIN ci.commande c
             WHERE p.supplier = :supplier
               AND c.createdAt >= :from
               AND c.createdAt < :to'
        )
        ->setParameter('supplier', $supplier)
        ->setParameter('from', $from)
        ->setParameter('to', $to)
        ->getSingleScalarResult();
        return (float) ($result ?? 0.0);
    }

    public function getOrderCountBySupplier(User $supplier, DateTimeInterface $from, DateTimeInterface $to): int
    {
        return (int) $this->getEntityManager()->createQuery(
            'SELECT COUNT(DISTINCT c.id)
             FROM App\Entity\Commande c
             JOIN c.commandeItems ci
             JOIN ci.product p
             WHERE p.supplier = :supplier
               AND c.createdAt >= :from
               AND c.createdAt < :to'
        )
        ->setParameter('supplier', $supplier)
        ->setParameter('from', $from)
        ->setParameter('to', $to)
        ->getSingleScalarResult();
    }

    public function getAverageOrderValueBySupplier(User $supplier, DateTimeInterface $from, DateTimeInterface $to): float
    {
        $count = $this->getOrderCountBySupplier($supplier, $from, $to);
        if ($count === 0) return 0.0;
        return round($this->getRevenueBySupplier($supplier, $from, $to) / $count, 2);
    }

    public function getRevenueByMonthBySupplier(User $supplier, int $months = 6): array
    {
        $result = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $from = (new \DateTime("first day of -$i month"))->setTime(0, 0, 0);
            $to   = (new \DateTime("first day of -" . ($i - 1) . " month"))->setTime(0, 0, 0);
            if ($i === 0) {
                $to = (new \DateTime('first day of next month'))->setTime(0, 0, 0);
            }
            $result[] = [
                'label'   => $from->format('M Y'),
                'revenue' => $this->getRevenueBySupplier($supplier, $from, $to),
            ];
        }
        return $result;
    }

    public function getBestSellingBooksBySupplier(User $supplier, int $limit = 5): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT p.id, p.name, p.author, p.image, SUM(ci.quantity) as total_sold
             FROM App\Entity\CommandeItem ci
             JOIN ci.product p
             WHERE p.supplier = :supplier
             GROUP BY p.id, p.name, p.author, p.image
             ORDER BY total_sold DESC'
        )
        ->setParameter('supplier', $supplier)
        ->setMaxResults($limit)
        ->getArrayResult();
    }
}
