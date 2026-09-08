<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Session\AttachSessionTopics;
use App\Actions\Session\EnrichSession;
use App\Actions\Session\PublishSessionContent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\Session\AttachSessionTopicsRequest;
use App\Http\Requests\UpdateSessionRequest;
use App\Http\Resources\SessionResource;
use App\Models\CourseSession;

class SessionController extends Controller
{
    public function show(
        CourseSession $session
    ): SessionResource {
        $this->authorize('view', $session);

        $session->load([
            'topics',
            'materials',
        ]);

        return new SessionResource($session);
    }

    public function update(
        UpdateSessionRequest $request,
        CourseSession $session,
        EnrichSession $action,
    ): SessionResource {
        $this->authorize('update', $session);

        $session = $action->handle(
            $session,
            $request->validated()
        );

        return new SessionResource($session);
    }

    public function topics(
        AttachSessionTopicsRequest $request,
        CourseSession $session,
        AttachSessionTopics $action,
    ): SessionResource {
        $this->authorize('update', $session);

        $session = $action->handle(
            $session,
            $request->validated('topics')
        );

        return new SessionResource(
            $session->load('topics')
        );
    }

    public function publish(
        CourseSession $session,
        PublishSessionContent $action,
    ): SessionResource {
        $this->authorize('publish', $session);

        $session = $action->handle($session);

        return new SessionResource($session);
    }
}
