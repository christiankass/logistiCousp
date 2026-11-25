<?php

namespace App\Modules\Requests\Http\Controllers;

use App\Modules\Core\Workflow\WorkflowService;
use App\Modules\Requests\Services\RequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Actions de workflow sur une demande (sous-ressources en POST, jamais un
 * PATCH du statut). Chacune accepte If-Match (version) et renvoie la fiche
 * à jour avec son ETag.
 */
class RequestActionController
{
    public function __construct(
        private readonly RequestService $service,
        private readonly RequestController $read,
    ) {}

    /** POST /requests/{id}/submit */
    public function submit(Request $request, int $id): JsonResponse
    {
        $this->service->submit($this->userId($request), $id, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/decisions { decision, comment, allow_partial?, allocation? } */
    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(WorkflowService::DECISIONS)],
            'comment' => ['nullable', 'string', 'max:1000'],
            'allow_partial' => ['sometimes', 'boolean'],
            'allocation' => ['sometimes', 'array', 'max:100'],
            'allocation.*.item_id' => ['required', 'integer'],
            'allocation.*.warehouse_id' => ['required', 'integer'],
            'allocation.*.quantity' => ['required', 'numeric', 'min:0', 'max:99999999999'],
        ]);
        /** @var array{decision:string, comment?:string|null, allow_partial?:bool, allocation?:list<array{item_id:int, warehouse_id:int, quantity:float|int|string}>} $data */
        $this->service->decide($this->userId($request), $id, $data, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/prepare */
    public function prepare(Request $request, int $id): JsonResponse
    {
        $this->service->prepare($this->userId($request), $id, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/ship { carrier?, waybill_number?, comment? } */
    public function ship(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'carrier' => ['nullable', 'string', 'max:200'],
            'waybill_number' => ['nullable', 'string', 'max:80'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        /** @var array{carrier?:string|null, waybill_number?:string|null, comment?:string|null} $data */
        $this->service->ship($this->userId($request), $id, $data, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/receipt { lines?: [{ item_id, qty_received, reason? }], comment? } */
    public function receipt(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
            'lines' => ['sometimes', 'array', 'max:100'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty_received' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'lines.*.reason' => ['nullable', 'string', 'max:300'],
        ]);
        /** @var array{lines?:list<array{item_id:int, qty_received:float|int|string, reason?:string|null}>, comment?:string|null} $data */
        $this->service->receive($this->userId($request), $id, $data, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/cancel { reason } */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, (string) $data['reason'], RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    /** POST /requests/{id}/close { reason? } */
    public function close(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $this->service->close($this->userId($request), $id, $data['reason'] ?? null, RequestController::version($request));

        return $this->read->respond($this->userId($request), $id);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
