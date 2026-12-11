<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CandidateRequest;
use App\Models\Candidate;
use App\Models\CandidateEvent;
use App\Models\Stage;
use App\Services\CvFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ứng viên — chuyển từ viewPipeline/openAddCandidate/openCandidate của app cũ (index.html:478-631). */
class CandidateController extends Controller
{
    public function stages(): JsonResponse
    {
        return response()->json(['data' => Stage::ordered()]);
    }

    /** Toàn bộ ứng viên (cả đã loại/rút — giao diện tự lọc), mới đổi vòng lên trước như app cũ. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['job_id' => ['nullable', 'uuid']]);
        $rows = Candidate::with(['job:id,title,department', 'pooler:id,name'])
            ->when($request->query('job_id'), fn ($q, $id) => $q->where('job_id', $id))
            ->orderByDesc('stage_changed_at')->orderBy('full_name')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function show(Candidate $candidate): JsonResponse
    {
        return response()->json(['data' => $candidate->load(['job:id,title,department', 'pooler:id,name']), 'events' => $this->events($candidate)]);
    }

    public function store(CandidateRequest $request): JsonResponse
    {
        $c = Candidate::create($request->validated());
        Audit::log('candidates.create', $c, ['full_name' => $c->full_name]);

        return response()->json(['data' => $c->fresh()->load('job:id,title,department')], 201);
    }

    public function update(CandidateRequest $request, Candidate $candidate): JsonResponse
    {
        $from = $candidate->only(['stage', 'status']);
        $candidate->update($request->validated());
        $this->auditChanges($candidate, $from);

        return response()->json(['data' => $candidate->fresh()->load('job:id,title,department')]);
    }

    /** Kéo thả trên kanban. App cũ không chặn ở giao diện; ở đây bắt buộc quyền candidates.edit (route). */
    public function stage(Request $request, Candidate $candidate): JsonResponse
    {
        $data = $request->validate(['stage' => ['required', 'string', Rule::exists('stages', 'key')]],
            [], ['stage' => 'vòng']);
        $from = $candidate->only(['stage', 'status']);
        $candidate->update(['stage' => $data['stage']]);
        $this->auditChanges($candidate, $from);

        return response()->json(['data' => $candidate->fresh()->load('job:id,title,department')]);
    }

    /** "Loại ứng viên" / "Mở lại". */
    public function status(Request $request, Candidate $candidate): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(Candidate::STATUSES)]], [], ['status' => 'trạng thái']);
        $from = $candidate->only(['stage', 'status']);
        $candidate->update(['status' => $data['status']]);
        $this->auditChanges($candidate, $from);

        return response()->json(['data' => $candidate->fresh()->load('job:id,title,department')]);
    }

    public function note(Request $request, Candidate $candidate): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']], [], ['body' => 'ghi chú']);
        $body = trim($data['body']);
        abort_if($body === '', 422, 'Ghi chú đang trống.');
        CandidateEvent::create(['candidate_id' => $candidate->id, 'type' => 'note', 'body' => $body]);

        return response()->json(['events' => $this->events($candidate)], 201);
    }

    /**
     * "Giữ hồ sơ": đưa vào pool nhân sự dự phòng (hoặc sửa ghi chú / nhóm / ngày xem lại nếu đã ở trong pool).
     * Độc lập với vòng và trạng thái: ứng viên đã loại vì hết suất vẫn giữ được.
     */
    public function pool(Request $request, Candidate $candidate): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['nullable', 'string', 'max:60'],
            'review_on' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['note' => 'ghi chú', 'tags' => 'nhóm phù hợp', 'tags.*' => 'nhóm phù hợp', 'review_on' => 'ngày xem lại']);
        $tags = array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $data['tags'] ?? []), 'strlen')));
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $isNew = ! $candidate->pool_at;

        $candidate->forceFill([
            'pool_at' => $candidate->pool_at ?? now(),
            'pool_by' => $isNew ? $request->user()->id : $candidate->pool_by,
            'pool_note' => $note, 'pool_tags' => $tags ?: null, 'pool_review_on' => $data['review_on'] ?? null,
        ])->save();

        $body = ($isNew ? 'Giữ hồ sơ vào pool dự phòng' : 'Cập nhật thông tin pool dự phòng')
            .($tags ? ' · '.implode(', ', $tags) : '').($note ? "\n".$note : '');
        CandidateEvent::create(['candidate_id' => $candidate->id, 'type' => 'pool', 'body' => $body]);
        Audit::log($isNew ? 'candidates.pool_add' : 'candidates.pool_update', $candidate, ['tags' => $tags, 'review_on' => $data['review_on'] ?? null]);

        return response()->json([
            'data' => $candidate->fresh()->load(['job:id,title,department', 'pooler:id,name']),
            'events' => $this->events($candidate),
            'message' => $isNew ? 'Đã giữ hồ sơ vào pool dự phòng' : 'Đã cập nhật pool dự phòng',
        ]);
    }

    /** Bỏ khỏi pool dự phòng (vd đã tuyển được, hoặc không còn phù hợp). */
    public function unpool(Request $request, Candidate $candidate): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']], [], ['reason' => 'lý do']);
        abort_unless($candidate->pool_at, 422, 'Ứng viên không nằm trong pool dự phòng.');
        $candidate->forceFill(['pool_at' => null, 'pool_by' => null, 'pool_note' => null, 'pool_tags' => null, 'pool_review_on' => null])->save();
        $reason = trim((string) ($data['reason'] ?? ''));
        CandidateEvent::create(['candidate_id' => $candidate->id, 'type' => 'pool', 'body' => 'Bỏ khỏi pool dự phòng'.($reason !== '' ? "\n".$reason : '')]);
        Audit::log('candidates.pool_remove', $candidate, ['reason' => $reason ?: null]);

        return response()->json([
            'data' => $candidate->fresh()->load(['job:id,title,department', 'pooler:id,name']),
            'events' => $this->events($candidate),
            'message' => 'Đã bỏ khỏi pool dự phòng',
        ]);
    }

    public function destroy(Candidate $candidate, CvFiles $files): JsonResponse
    {
        $candidate->delete(); // candidate_events xoá theo (cascade)
        $files->purge($candidate->id);
        Audit::log('candidates.delete', $candidate, ['full_name' => $candidate->full_name, 'email' => $candidate->email]);

        return response()->json(null, 204);
    }

    private function auditChanges(Candidate $c, array $from): void
    {
        if ($c->wasChanged('stage')) {
            Audit::log('candidates.stage', $c, ['from' => $from['stage'], 'to' => $c->stage]);
        }
        if ($c->wasChanged('status')) {
            Audit::log('candidates.status', $c, ['from' => $from['status'], 'to' => $c->status]);
        }
    }

    private function events(Candidate $c)
    {
        return $c->events()->with('author:id,name')
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (CandidateEvent $e) => [
                'id' => $e->id, 'type' => $e->type, 'body' => $e->body,
                'from_stage' => $e->from_stage, 'to_stage' => $e->to_stage,
                'created_at' => $e->created_at, 'author' => $e->author?->name,
            ]);
    }
}
