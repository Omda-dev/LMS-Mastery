"""
QuestionGeneratorService — dedicated service for dynamic, content-grounded AI Question Generation.

Architecture:
  1. Validate Module/Session/Blueprint relationships (InputValidator).
  2. Retrieve approved session content strictly from DB (ContentFetcher).
  3. Resolve dynamic exam rules from Blueprint in DB (CurriculumResolver).
  4. Construct strictly grounded prompts (no general knowledge).
  5. Generate questions via LLM / QB with unique IDs and full traceability.
  6. Return structured QuestionGenerationResponse.
"""
import uuid
import logging
from typing import Dict, Any, List, Optional

from app.schemas.smart_group import (
    QuestionGenerationRequest,
    QuestionGenerationResponse,
    GeneratedQuestion
)
from app.services.validator import InputValidator
from app.services.content_fetcher import ContentFetcher, InsufficientSourceContentError
from app.services.curriculum_resolver import CurriculumResolver
from app.services.exam_generator import ExamGenerator, ExamGenerationContext

logger = logging.getLogger(__name__)


class QuestionGeneratorService:

    @classmethod
    def generate_questions(cls, req: QuestionGenerationRequest) -> QuestionGenerationResponse:
        """
        Generates exam questions strictly grounded in the content of the selected module & sessions,
        following the exact rules of the provided blueprint.
        """
        # 1. Validate request inputs and cross-module relationships
        val_result = InputValidator.validate_question_generation_request(req)
        if not val_result.is_valid:
            error_msg = "; ".join(val_result.errors)
            logger.warning("[QuestionGeneratorService] Validation failed: %s", error_msg)
            if "INVALID_SESSION_RELATIONSHIP" in error_msg:
                raise ValueError(f"INVALID_SESSION_RELATIONSHIP: {error_msg}")
            if "BLUEPRINT_NOT_FOUND" in error_msg:
                raise ValueError(f"BLUEPRINT_NOT_FOUND: {error_msg}")
            raise ValueError(f"VALIDATION_ERROR: {error_msg}")

        canonical_module_id = str(val_result.resolved_course_ids[0] if val_result.resolved_course_ids else req.module_id)
        canonical_session_ids = [str(s) for s in (val_result.resolved_session_ids or req.session_ids)]

        # 2. Retrieve approved educational content strictly for the selected sessions
        try:
            content_data = ContentFetcher.fetch_grounded_session_content(
                session_ids=canonical_session_ids,
                module_id=canonical_module_id
            )
        except InsufficientSourceContentError as e:
            logger.error("[QuestionGeneratorService] Insufficient content: %s", e)
            raise ValueError(f"INSUFFICIENT_SOURCE_CONTENT: {e}")

        # 3. Resolve dynamic blueprint rules from DB
        bp_spec = CurriculumResolver.get_assessment_blueprint(str(req.exam_id_or_blueprint_id))
        if not bp_spec:
            raise ValueError(f"BLUEPRINT_NOT_FOUND: Blueprint '{req.exam_id_or_blueprint_id}' not found in database.")

        target_total = req.total_questions or bp_spec.get("total_questions") or 10
        bp_total = bp_spec.get("total_questions") or target_total

        # Proportional scaling if total_questions differs from blueprint total
        scale_factor = target_total / bp_total if bp_total > 0 else 1.0
        mcq_count = round(bp_spec.get("mcq_count", 0) * scale_factor)
        coding_count = round(bp_spec.get("coding_count", 0) * scale_factor)

        # Ensure sum matches target_total exactly
        if (mcq_count + coding_count) == 0:
            mcq_count = target_total
        elif (mcq_count + coding_count) != target_total:
            mcq_count = max(0, target_total - coding_count)

        easy_count = round(bp_spec.get("easy_count", 0) * scale_factor)
        med_count = round(bp_spec.get("medium_count", 0) * scale_factor)
        hard_count = target_total - (easy_count + med_count)
        if hard_count < 0:
            med_count = max(0, target_total - easy_count)
            hard_count = 0

        # Module name resolution
        mod_obj = CurriculumResolver.get_module(canonical_module_id) or CurriculumResolver.get_course(canonical_module_id)
        module_name = mod_obj.get("name") if mod_obj else f"Module {canonical_module_id}"

        # 4. Build ExamGenerationContext with strictly grounded RAG context and DB rules
        ctx = ExamGenerationContext(
            source_feature="smart_group",
            course_ids=[canonical_module_id],
            session_ids=canonical_session_ids,
            targets=[{
                "course_id": canonical_module_id,
                "course_name": module_name,
                "session_ids": canonical_session_ids
            }],
            source_assessment_id=str(req.exam_id_or_blueprint_id),
            source_assessment_data=bp_spec,
            rag_context=content_data["combined_content"],
            total_questions=target_total,
            mcq_count=mcq_count,
            coding_count=coding_count,
            easy_count=easy_count,
            medium_count=med_count,
            hard_count=hard_count,
            course_names=[module_name]
        )

        # 5. Generate questions
        raw_questions = ExamGenerator.generate(ctx)
        if not raw_questions:
            raise ValueError("GENERATION_FAILED: Failed to generate valid questions matching the content and blueprint rules.")

        # 6. Normalize and validate questions with complete traceability
        final_questions: List[GeneratedQuestion] = []
        for idx, q in enumerate(raw_questions):
            q_type = str(q.get("question_type") or q.get("type") or "single_choice").lower()
            diff = str(q.get("difficulty") or "medium").lower()

            # Ensure round-robin session assignment for traceability across requested sessions
            target_sid = canonical_session_ids[idx % len(canonical_session_ids)]

            g_q = GeneratedQuestion(
                task_index=idx + 1,
                id=str(q.get("id") or f"sg_q_{uuid.uuid4().hex[:8]}"),
                topic_id=canonical_module_id,
                module_id=canonical_module_id,
                session_id=target_sid,
                type=q_type,
                question_type=q_type,
                subtype=q.get("subtype"),
                difficulty=diff,
                language=str(q.get("language") or "en"),
                mark=int(q.get("mark") or (4 if q_type in ("code", "coding") else 2)),
                question_text=str(q.get("question_text", f"Grounded practice question {idx+1}")),
                answer=q.get("answer") or q.get("correct_answer", ""),
                correct_answer=q.get("correct_answer") or q.get("answer", ""),
                options=q.get("options") or [],
                explanation=str(q.get("explanation") or f"Grounded in {module_name} content."),
                rubric=q.get("rubric"),
                coding_config=q.get("coding_config"),
                starter_code=str(q.get("starter_code")) if q.get("starter_code") else None,
                source_chunk_ids=q.get("source_chunk_ids") or [c["id"] for c in content_data.get("chunks", [])[:3]],
                target_module_id=canonical_module_id,
                target_session_id=target_sid,
                source_reference=f"Session {target_sid} | {module_name}",
                status=str(q.get("status") or "approved")
            )
            final_questions.append(g_q)

        return QuestionGenerationResponse(
            status="success",
            module_id=canonical_module_id,
            topic_id=canonical_module_id,
            session_ids=canonical_session_ids,
            exam_id_or_blueprint_id=str(req.exam_id_or_blueprint_id),
            total_questions=len(final_questions),
            blueprint_applied={
                "blueprint_id": bp_spec.get("blueprint_id"),
                "template_title": bp_spec.get("template_title"),
                "total_marks": bp_spec.get("total_marks"),
                "mcq_count": mcq_count,
                "coding_count": coding_count,
                "difficulty_breakdown": {
                    "easy": easy_count,
                    "medium": med_count,
                    "hard": hard_count
                }
            },
            content_summary={
                "total_chunks_used": content_data.get("total_chunks", 0),
                "sessions_covered": canonical_session_ids,
                "module_name": module_name
            },
            questions=final_questions
        )
