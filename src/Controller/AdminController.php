<?php

namespace App\Controller;

use App\Repository\CommandeRepository;
use App\Repository\ProductRepository;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
class AdminController extends AbstractController
{
    #[Route('/dashboard', name: 'app_admin_dashboard')]
    public function dashboard(
        CommandeRepository $commandeRepository,
        ProductRepository  $productRepository,
        UserRepository     $userRepository,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        // ── Date boundaries ────────────────────────────────────────────
        $thisMonthStart = (new \DateTime('first day of this month'))->setTime(0, 0, 0);
        $nextMonthStart = (new \DateTime('first day of next month'))->setTime(0, 0, 0);
        $lastMonthStart = (new \DateTime('first day of last month'))->setTime(0, 0, 0);

        // ── Revenue (admin keeps 70%) ───────────────────────────────────
        $revenueThisMonthRaw = $commandeRepository->getRevenue($thisMonthStart, $nextMonthStart);
        $revenueLastMonthRaw = $commandeRepository->getRevenue($lastMonthStart, clone $thisMonthStart);
        $revenueThisMonth = round($revenueThisMonthRaw * 0.70, 2);
        $revenueLastMonth = round($revenueLastMonthRaw * 0.70, 2);
        $revenueChange    = $revenueLastMonth > 0
            ? round((($revenueThisMonth - $revenueLastMonth) / $revenueLastMonth) * 100, 1)
            : null;

        // ── Orders ────────────────────────────────────────────────────
        $ordersThisMonth = $commandeRepository->getOrderCount($thisMonthStart, $nextMonthStart);
        $ordersLastMonth = $commandeRepository->getOrderCount($lastMonthStart, clone $thisMonthStart);
        $ordersChange    = $ordersLastMonth > 0
            ? round((($ordersThisMonth - $ordersLastMonth) / $ordersLastMonth) * 100, 1)
            : null;

        $avgOrderValue   = round($commandeRepository->getAverageOrderValue(clone $thisMonthStart, clone $nextMonthStart) * 0.70, 2);
        $pendingOrders   = $commandeRepository->getPendingCount();
        $statusBreakdown = $commandeRepository->getStatusBreakdown();
        $revenueByMonth  = array_map(
            fn($m) => ['label' => $m['label'], 'revenue' => round($m['revenue'] * 0.70, 2)],
            $commandeRepository->getRevenueByMonth(6)
        );
        $bestSellers     = $commandeRepository->getBestSellingBooks(5);

        // ── Books ─────────────────────────────────────────────────────
        $topRated        = $productRepository->getTopRatedBooks(5);
        $leastRated      = $productRepository->getLeastRatedBooks(5);
        $genreStats      = $productRepository->getGenreReadStats(8);
        $lowStock        = $productRepository->getLowStockBooks(5);
        $outOfStockCount = $productRepository->getOutOfStockCount();
        $totalBooks      = $productRepository->count([]);

        // ── Users ─────────────────────────────────────────────────────
        $totalCustomers  = $userRepository->getCustomerCount();
        $totalPublishers = $userRepository->getPublisherCount();

        return $this->render('admin/dashboard.html.twig', [
            'revenueThisMonth' => $revenueThisMonth,
            'revenueLastMonth' => $revenueLastMonth,
            'revenueChange'    => $revenueChange,
            'ordersThisMonth'  => $ordersThisMonth,
            'ordersLastMonth'  => $ordersLastMonth,
            'ordersChange'     => $ordersChange,
            'avgOrderValue'    => $avgOrderValue,
            'pendingOrders'    => $pendingOrders,
            'statusBreakdown'  => $statusBreakdown,
            'revenueByMonth'   => $revenueByMonth,
            'bestSellers'      => $bestSellers,
            'topRated'         => $topRated,
            'leastRated'       => $leastRated,
            'genreStats'       => $genreStats,
            'lowStock'         => $lowStock,
            'outOfStockCount'  => $outOfStockCount,
            'totalBooks'       => $totalBooks,
            'totalCustomers'   => $totalCustomers,
            'totalPublishers'  => $totalPublishers,
            'currentMonth'     => (new \DateTime())->format('F Y'),
        ]);
    }
}
