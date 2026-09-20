import logging
from typing import List, Dict, Any, Optional
from app.schemas.daily_plan import PriorityItem

logger = logging.getLogger(__name__)

def get_rule_attr(rule, attr, default=None):
    if isinstance(rule, dict):
        return rule.get(attr, default)
    return getattr(rule, attr, default)

class RAGContextBuilder:
    """
    Synthesizes and structures content retrieved from relational and embedding tables
    into clean context blocks for the AI Core Layer.
    """

    @classmethod
    def build_daily_plan_context(
        cls,
        priority_rules: List[PriorityItem],
        retrieved_data: Dict[str, Any]
    ) -> str:
        """
        Builds grounded context section per priority rule for the Daily Plan prompt.
        """
        topics = retrieved_data.get("topics", {})
        sessions = retrieved_data.get("sessions", {})
        documents = retrieved_data.get("documents", [])
        materials = retrieved_data.get("materials", [])
        assessment_embeddings = retrieved_data.get("assessment_embeddings", [])
        assessments = retrieved_data.get("assessments", {})
        assignments = retrieved_data.get("assignments", {})

        context_lines = []

        for idx, rule in enumerate(priority_rules):
            p_rank = get_rule_attr(rule, "priority", idx + 1)
            p_reason = get_rule_attr(rule, "reason") or "Core mastery focus"
            rule_mod_ids = get_rule_attr(rule, "module_ids")
            rule_mod_id = get_rule_attr(rule, "module_id")
            rule_modules = rule_mod_ids or ([rule_mod_id] if rule_mod_id else [])
            rule_sessions = get_rule_attr(rule, "session_ids") or []

            context_lines.append(f"### PRIORITY TIER {p_rank}: Focus Reason: {p_reason}")

            # 1. Module / Topic definitions
            mod_summaries = []
            for m_id in rule_modules:
                t = topics.get(str(m_id))
                if t:
                    desc = t.get("description") or "No detailed syllabus description."
                    mod_summaries.append(f"- Module '{m_id}' ({t.get('name', 'Topic')}): {desc}")
                else:
                    mod_summaries.append(f"- Module '{m_id}': Specific course module")
            if mod_summaries:
                context_lines.append("  Target Modules:")
                context_lines.extend(["    " + m for m in mod_summaries])

            # 2. Session details
            sess_summaries = []
            for s_id in rule_sessions:
                s = sessions.get(str(s_id))
                if s:
                    sess_summaries.append(f"- Session '{s_id}' (Seq #{s.get('sequence')}, Topic: {s.get('topic_name')})")
                else:
                    sess_summaries.append(f"- Session '{s_id}'")
            if sess_summaries:
                context_lines.append("  Target Sessions:")
                context_lines.extend(["    " + s for s in sess_summaries])

            # 3. Matching document chunks (readings, transcripts)
            matching_docs = [
                d for d in documents 
                if (d.get("module_id") in rule_modules or d.get("session_id") in rule_sessions)
            ]
            if matching_docs:
                context_lines.append("  Retrieved Course Content Chunks:")
                for d in matching_docs[:3]:
                    snippet = (d.get("content") or "").strip()[:250].replace("\n", " ")
                    context_lines.append(f"    * [{d.get('content_type', 'Document')} - {d.get('source_file', 'Source')}]: {snippet}...")

            # 4. Matching material chunks
            matching_mats = [
                m for m in materials
                if m.get("session_id") in rule_sessions
            ]
            if matching_mats:
                context_lines.append("  Session Instructional Chunks:")
                for m in matching_mats[:3]:
                    snippet = (m.get("content") or "").strip()[:250].replace("\n", " ")
                    context_lines.append(f"    * [{m.get('title', 'Material')}]: {snippet}...")

            context_lines.append("")

        # Global Assessment Context
        if assessment_embeddings or assessments or assignments:
            context_lines.append("### SOURCE ASSESSMENTS CONTEXT:")
            for a_id, a_meta in assessments.items():
                context_lines.append(f"  - Source Exam '{a_id}': Title '{a_meta.get('title')}' (Status: {a_meta.get('status')})")
            for asgn_id, asgn_meta in assignments.items():
                context_lines.append(f"  - Source Assignment '{asgn_id}': Title '{asgn_meta.get('title')}'")

            if assessment_embeddings:
                context_lines.append("  Retrieved Questions / Concepts from Embeddings Table:")
                for emb in assessment_embeddings[:4]:
                    q_snippet = (emb.get("content_chunk") or "").strip()[:200].replace("\n", " ")
                    context_lines.append(f"    * [Assessment {emb.get('assessment_id')}]: {q_snippet}...")

        return "\n".join(context_lines)

    @classmethod
    def build_smart_group_context(
        cls,
        assessment_type: str,
        assessment_id: Optional[str],
        module_ids: List[str],
        session_ids: List[str],
        group_aim: Optional[str],
        retrieved_data: Dict[str, Any]
    ) -> str:
        """
        Builds grounded context section for the Smart Group Practice Exam prompt.
        """
        topics = retrieved_data.get("topics", {})
        sessions = retrieved_data.get("sessions", {})
        documents = retrieved_data.get("documents", [])
        materials = retrieved_data.get("materials", [])
        assessment_embeddings = retrieved_data.get("assessment_embeddings", [])

        lines = [
            f"Assessment Type: {assessment_type}",
            f"Source Assessment ID: {assessment_id or 'None'}",
            f"Group Aim: {group_aim or 'Targeted mastery remediation and practice'}",
            "",
            "### TARGET TOPICS & SESSIONS FROM DATABASE:"
        ]

        for m_id in module_ids:
            t = topics.get(str(m_id))
            if t:
                lines.append(f"- Module '{m_id}' ({t.get('name', '')}): {t.get('description', '')}")
            else:
                lines.append(f"- Module '{m_id}'")

        for s_id in session_ids:
            s = sessions.get(str(s_id))
            if s:
                lines.append(f"- Session '{s_id}' (Sequence #{s.get('sequence')}, Topic: {s.get('topic_name')})")
            else:
                lines.append(f"- Session '{s_id}'")

        if documents or materials:
            lines.append("\n### RELEVANT COURSE CONTENT CHUNKS:")
            for d in documents[:5]:
                snippet = (d.get("content") or "").strip()[:300].replace("\n", " ")
                lines.append(f"* [{d.get('source_file', 'Doc')}]: {snippet}")
            for m in materials[:3]:
                snippet = (m.get("content") or "").strip()[:300].replace("\n", " ")
                lines.append(f"* [{m.get('title', 'Material')}]: {snippet}")

        if assessment_embeddings:
            lines.append("\n### EXISTING ASSESSMENT QUESTIONS (DO NOT DUPLICATE, USE AS CALIBRATION):")
            for emb in assessment_embeddings[:6]:
                chunk = (emb.get("content_chunk") or "").strip()[:250].replace("\n", " ")
                lines.append(f"* [Existing Q]: {chunk}")

        return "\n".join(lines)
