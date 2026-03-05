<?php

namespace App\Controller;

use App\Entity\Supplier;
use App\Form\SupplierType;
use App\Repository\CommandeRepository;
use App\Repository\ProductRepository;
use App\Repository\SupplierRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/supplier')]
final class SupplierController extends AbstractController
{
    // ------------------------------------------------------------------ //
    //  Publisher KPI Dashboard                                            //
    // ------------------------------------------------------------------ //

    #[Route('/dashboard', name: 'app_supplier_dashboard', methods: ['GET'])]
    public function dashboard(
        CommandeRepository $commandeRepository,
        ProductRepository  $productRepository,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_SUPPLIER');

        /** @var \App\Entity\User $supplier */
        $supplier = $this->getUser();

        // ── Date boundaries ────────────────────────────────────────────
        $thisMonthStart = (new \DateTime('first day of this month'))->setTime(0, 0, 0);
        $nextMonthStart = (new \DateTime('first day of next month'))->setTime(0, 0, 0);
        $lastMonthStart = (new \DateTime('first day of last month'))->setTime(0, 0, 0);

        // ── Revenue (publisher keeps 30%) ──────────────────────────────
        $revenueThisMonthRaw = $commandeRepository->getRevenueBySupplier($supplier, $thisMonthStart, $nextMonthStart);
        $revenueLastMonthRaw = $commandeRepository->getRevenueBySupplier($supplier, $lastMonthStart, clone $thisMonthStart);
        $revenueThisMonth = round($revenueThisMonthRaw * 0.30, 2);
        $revenueLastMonth = round($revenueLastMonthRaw * 0.30, 2);
        $revenueChange    = $revenueLastMonth > 0
            ? round((($revenueThisMonth - $revenueLastMonth) / $revenueLastMonth) * 100, 1)
            : null;

        // ── Orders ─────────────────────────────────────────────────────
        $ordersThisMonth = $commandeRepository->getOrderCountBySupplier($supplier, $thisMonthStart, $nextMonthStart);
        $ordersLastMonth = $commandeRepository->getOrderCountBySupplier($supplier, $lastMonthStart, clone $thisMonthStart);
        $ordersChange    = $ordersLastMonth > 0
            ? round((($ordersThisMonth - $ordersLastMonth) / $ordersLastMonth) * 100, 1)
            : null;

        $avgOrderValue = round(
            $commandeRepository->getAverageOrderValueBySupplier($supplier, clone $thisMonthStart, clone $nextMonthStart) * 0.30,
            2
        );

        // ── Revenue trend (30% share per month) ───────────────────────
        $revenueByMonth = array_map(
            fn($m) => ['label' => $m['label'], 'revenue' => round($m['revenue'] * 0.30, 2)],
            $commandeRepository->getRevenueByMonthBySupplier($supplier, 6)
        );

        // ── Books scoped to this publisher ────────────────────────────
        $bestSellers     = $commandeRepository->getBestSellingBooksBySupplier($supplier, 5);
        $topRated        = $productRepository->getTopRatedBooksBySupplier($supplier, 5);
        $leastRated      = $productRepository->getLeastRatedBooksBySupplier($supplier, 5);
        $genreStats      = $productRepository->getGenreReadStatsBySupplier($supplier, 8);
        $lowStock        = $productRepository->getLowStockBooksBySupplier($supplier, 5);
        $outOfStockCount = $productRepository->getOutOfStockCountBySupplier($supplier);
        $totalBooks      = $productRepository->countBySupplier($supplier);

        return $this->render('supplier/dashboard.html.twig', [
            'revenueThisMonth' => $revenueThisMonth,
            'revenueLastMonth' => $revenueLastMonth,
            'revenueChange'    => $revenueChange,
            'ordersThisMonth'  => $ordersThisMonth,
            'ordersLastMonth'  => $ordersLastMonth,
            'ordersChange'     => $ordersChange,
            'avgOrderValue'    => $avgOrderValue,
            'revenueByMonth'   => $revenueByMonth,
            'bestSellers'      => $bestSellers,
            'topRated'         => $topRated,
            'leastRated'       => $leastRated,
            'genreStats'       => $genreStats,
            'lowStock'         => $lowStock,
            'outOfStockCount'  => $outOfStockCount,
            'totalBooks'       => $totalBooks,
            'currentMonth'     => (new \DateTime())->format('F Y'),
        ]);
    }

    // ------------------------------------------------------------------ //
    //  Legacy Supplier entity CRUD (admin only)                          //
    // ------------------------------------------------------------------ //

    #[Route(name: 'app_supplier_index', methods: ['GET'])]
    public function index(SupplierRepository $supplierRepository): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->render('supplier/index.html.twig', [
            'suppliers' => $supplierRepository->findAll(),
        ]);
    }

    #[Route('/new', name: 'app_supplier_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $supplier = new Supplier();
        $form = $this->createForm(SupplierType::class, $supplier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($supplier);
            $entityManager->flush();

            return $this->redirectToRoute('app_supplier_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('supplier/new.html.twig', [
            'supplier' => $supplier,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_supplier_show', methods: ['GET'])]
    public function show(Supplier $supplier): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->render('supplier/show.html.twig', [
            'supplier' => $supplier,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_supplier_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Supplier $supplier, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $form = $this->createForm(SupplierType::class, $supplier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            return $this->redirectToRoute('app_supplier_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('supplier/edit.html.twig', [
            'supplier' => $supplier,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_supplier_delete', methods: ['POST'])]
    public function delete(Request $request, Supplier $supplier, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        if ($this->isCsrfTokenValid('delete'.$supplier->getId(), $request->getPayload()->getString('_token'))) {
            $entityManager->remove($supplier);
            $entityManager->flush();
        }

        return $this->redirectToRoute('app_supplier_index', [], Response::HTTP_SEE_OTHER);
    }
}
