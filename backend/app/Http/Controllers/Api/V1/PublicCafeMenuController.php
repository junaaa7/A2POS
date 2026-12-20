<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Modules\Cafe\PublicCafeMenuService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Modules\PublicCafeOrderRequest;
use App\Http\Requests\Modules\UploadPublicPaymentProofRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PublicCafeMenuController extends Controller
{
    public function __construct(
        private readonly PublicCafeMenuService $service
    ) {}

    public function show(string $qrToken): JsonResponse
    {
        try {
            $data = $this->service->getMenuByQrToken($qrToken);

            return response()->json(['data' => $data]);
        } catch (NotFoundHttpException $e) {
            return response()->json([
                'code' => 'INVALID_QR_TOKEN',
                'message' => $e->getMessage() ?: 'QR Code meja tidak valid atau sudah tidak berlaku.',
            ], 404);
        }
    }

    public function storeOrder(PublicCafeOrderRequest $request, string $qrToken): JsonResponse
    {
        try {
            $order = $this->service->placeOrderByQrToken($qrToken, $request->validated());

            return response()->json([
                'message' => 'Pesanan dibuat. Silakan scan QRIS dan unggah bukti pembayaran.',
                'data' => $order,
            ], 201);
        } catch (NotFoundHttpException $e) {
            return response()->json([
                'code' => 'INVALID_QR_TOKEN',
                'message' => $e->getMessage() ?: 'QR Code meja tidak valid atau sudah tidak berlaku.',
            ], 404);
        }
    }

    public function uploadPaymentProof(UploadPublicPaymentProofRequest $request, string $publicOrderToken): JsonResponse
    {
        try {
            $validated = $request->validated();
            $status = $this->service->uploadPaymentProof(
                $publicOrderToken,
                $request->file('proof_image'),
                $validated['sender_name'] ?? null
            );

            return response()->json([
                'message' => 'Bukti pembayaran berhasil diunggah. Menunggu verifikasi kasir.',
                'data' => $status,
            ]);
        } catch (NotFoundHttpException $e) {
            return response()->json([
                'code' => 'ORDER_NOT_FOUND',
                'message' => $e->getMessage() ?: 'Pesanan tidak ditemukan.',
            ], 404);
        }
    }

    public function orderStatus(string $publicOrderToken): JsonResponse
    {
        try {
            $status = $this->service->getPublicOrderStatus($publicOrderToken);

            return response()->json([
                'data' => $status,
            ]);
        } catch (NotFoundHttpException $e) {
            return response()->json([
                'code' => 'ORDER_NOT_FOUND',
                'message' => $e->getMessage() ?: 'Pesanan tidak ditemukan.',
            ], 404);
        }
    }
}
