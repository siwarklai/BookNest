<?php

namespace App\Controller;

use App\Repository\ProductRepository;
use App\Service\RecommendationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly RecommendationService $recommendationService,
        private readonly ProductRepository $productRepository,
    ) {}

    #[Route('/', name: 'app_root')]
    public function root(): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('app_admin_dashboard');
        }
        if ($this->isGranted('ROLE_SUPPLIER')) {
            return $this->redirectToRoute('app_supplier_dashboard');
        }
        return $this->redirectToRoute('app_home');
    }

    #[Route('/home', name: 'app_home')]
    public function index(): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('app_admin_dashboard');
        }
        if ($this->isGranted('ROLE_SUPPLIER')) {
            return $this->redirectToRoute('app_supplier_dashboard');
        }

        $user = $this->getUser();
        $recommendations = [];

        if ($user) {
            $recommendations = $this->recommendationService->getRecommendations($user, 8);
        } else {
            // For guests: show the most-finished books (popular)
            $all = $this->productRepository->findAll();
            usort($all, fn($a, $b) => $b->getFinishedReadsCount() <=> $a->getFinishedReadsCount());
            $recommendations = array_slice($all, 0, 8);
        }

        return $this->render('home/index.html.twig', [
            'recommendations' => $recommendations,
        ]);
    }
}

