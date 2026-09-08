<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Actions\Chatbot\CreateAiDocument;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chatbot\StoreDocumentRequest;
use App\Http\Resources\AiDocumentResource;
use Illuminate\Http\JsonResponse;

class AiDocumentController extends Controller
{
    public function store(
        StoreDocumentRequest $request,
        CreateAiDocument $action,
    ): JsonResponse {
        $document = $action->handle(
            $request->validated()
        );

        return (new AiDocumentResource($document))
            ->response()
            ->setStatusCode(201);
    }
}