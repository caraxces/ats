<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\OfferRequest;
use App\Models\Offer;
use App\Services\MailTemplates;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Offer letter — chuyển từ offerForm/openOffer/viewMail của app cũ (index.html:1461-1518, 1723-1755).
 * RLS cũ: đọc = is_hr() AND has_perm('offers','view'); ghi = is_hr() + trigger has_perm('offers', create|edit|delete).
 */
class OfferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Quản lý thấy tab Thư & Email nhưng RLS cũ chỉ cho HR đọc offer: trả danh sách rỗng, không báo lỗi.
        if (! $request->user()->isHr()) {
            return response()->json(['data' => [], 'restricted' => true]);
        }

        return response()->json(['data' => Offer::orderByDesc('created_at')->orderBy('candidate_name')->get()]);
    }

    public function show(Request $request, Offer $offer): JsonResponse
    {
        $this->hrOnly($request);

        return response()->json($this->detail($offer));
    }

    public function store(OfferRequest $request): JsonResponse
    {
        $this->hrOnly($request);
        $data = $request->validated();
        $data['status'] ??= 'draft';
        $offer = Offer::create($data);
        Audit::log('offers.create', $offer, ['candidate_name' => $offer->candidate_name, 'position_title' => $offer->position_title]);

        return response()->json($this->detail($offer->fresh()), 201);
    }

    public function update(OfferRequest $request, Offer $offer): JsonResponse
    {
        $this->hrOnly($request);
        $from = $offer->status;
        $offer->update($request->validated());
        if ($offer->wasChanged('status')) {
            Audit::log('offers.status', $offer, ['from' => $from, 'to' => $offer->status]);
        }

        return response()->json($this->detail($offer->fresh()));
    }

    public function destroy(Request $request, Offer $offer): JsonResponse
    {
        $this->hrOnly($request);
        $offer->delete(); // email_log.offer_id → null (giữ lịch sử email)
        Audit::log('offers.delete', $offer, ['candidate_name' => $offer->candidate_name, 'position_title' => $offer->position_title]);

        return response()->json(null, 204);
    }

    /** Offer + thư đã dựng từ mẫu offer_letter + email đã soạn cho offer này. */
    private function detail(Offer $offer): array
    {
        return [
            'data' => $offer,
            'letter' => MailTemplates::offerLetter($offer),
            'emails' => $offer->emails()->orderByDesc('created_at')
                ->get(['id', 'created_at', 'to_email', 'cc_email', 'subject', 'channel', 'status', 'error']),
        ];
    }

    private function hrOnly(Request $request): void
    {
        abort_unless($request->user()->isHr(), 403, 'Chỉ HR / Quản trị làm việc với offer letter.');
    }
}
