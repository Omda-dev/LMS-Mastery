"""
Deterministic Pattern Layer for everyday conversational queries.
Handles greetings, well-being inquiries, identity questions, gratitude, and farewells
in English and Arabic with 0 tokens, 0 LLM calls, and < 1ms latency.
"""
from __future__ import annotations
import re
from typing import Optional

# ---------------------------------------------------------------------------
# Normalization Helper
# ---------------------------------------------------------------------------

def _normalize_text(text: str) -> str:
    """Strip common punctuation, diacritics, and normalize whitespace."""
    t = text.lower().strip()
    # Join contractions instead of splitting them: "what's" -> "whats".
    # (Letting the punctuation class below strip the apostrophe would produce
    # "what s", which no pattern can match.)
    t = t.replace("\u2019", "").replace("\u2018", "").replace("'", "")
    # Remove standard punctuation — including the Arabic question mark (؟)
    # and Arabic comma (،), which otherwise survive and break anchored
    # pattern matches like "اشرحلى اكتلر؟".
    t = re.sub(r"[?!.,;:_\-—~`\"(){}\[\]/\\*^%$#@!+=<>|؟،]+", " ", t)
    # Remove Arabic tashkeel / diacritics
    t = re.sub(r"[\u064B-\u065F\u0670]", "", t)
    # Normalize Arabic alef forms (أ, إ, آ -> ا) and taa marbuta (ة -> ه)
    t = re.sub(r"[أإآ]", "ا", t)
    t = re.sub(r"ة", "ه", t)
    # Normalize multiple whitespaces
    t = re.sub(r"\s+", " ", t).strip()
    return t


# ---------------------------------------------------------------------------
# Pre-compiled Regex Patterns for Chitchat Categories
# ---------------------------------------------------------------------------

# 1. Greetings
_GREETING_PATTERNS = [
    re.compile(r"^(hi|hello|hey|heya|howdy|greetings|welcome)$", re.IGNORECASE),
    re.compile(r"^(good\s+(morning|afternoon|evening|day))(\s+to\s+you)?$", re.IGNORECASE),
    re.compile(r"^(hello|hi|hey)\s+(there|assistant|bot|ai|mastery)$", re.IGNORECASE),
    # Arabic greetings
    re.compile(r"^(مرحبا|مرحب|مرحبتين|مرحبا بك|مرحبا بكم|اهلا|اهلين|اهلا و سهلا|اهلا وسهلا|هاي|هلا|يا هلا|هلا والله)$"),
    re.compile(r"^(السلام عليكم|سلام عليكم|السلام عليكم و رحمه الله|وعليكم السلام|سلام)$"),
    re.compile(r"^(صباح الخير|صباح النور|صباح الورد|مساء الخير|مساء النور|مساء الورد)$"),
]

# 2. Well-being / How are you
_WELLBEING_PATTERNS = [
    re.compile(r"^(how\s+are\s+you|how\s+are\s+you\s+doing|how\s+is\s+it\s+going|hows\s+it\s+going|how\s+do\s+you\s+do|are\s+you\s+doing\s+well|how\s+are\s+things|how\s+is\s+everything)$", re.IGNORECASE),
    re.compile(r"^(how\s+are\s+you\s+today|how\s+are\s+you\s+doing\s+today)$", re.IGNORECASE),
    # Arabic well-being
    re.compile(r"^(كيف حالك|كيفك|شلونك|عامل ايه|ازيك|اخبارك|شخبارك|كيف الامور|كيف صحتك|كيف اصبحت|كيف امسيت)$"),
    re.compile(r"^(كيفك اليوم|كيف حالك اليوم|عامل ايه اليوم|ازيك اليوم)$"),
]

# 3. Identity / Bot Info / Capabilities / Model Inquiries
_IDENTITY_PATTERNS = [
    re.compile(r"^(who\s+are\s+you|what\s+is\s+your\s+name|what\s+are\s+you|whats\s+your\s+name|tell\s+me\s+about\s+yourself|introduce\s+yourself|what\s+can\s+you\s+do|what\s+is\s+mastery)$", re.IGNORECASE),
    re.compile(r"^(who\s+made\s+you|who\s+created\s+you|what\s+is\s+your\s+role|what\s+is\s+your\s+purpose)$", re.IGNORECASE),
    re.compile(r"^(what\s+is\s+the\s+(llm\s+)?model(\s+used|\s+that\s+is\s+used)?.*|which\s+(llm|model|ai).*|what\s+(llm|model|ai)\s+(are\s+you|powers\s+you|is\s+this|is\s+used).*|are\s+you\s+(gpt|chatgpt|gpt4|gpt\s*4|claude|gemini|llama).*)$", re.IGNORECASE),
    # Arabic identity
    re.compile(r"^(من انت|ما اسمك|عرف نفسك|عرفني بنفسك|ماذا تفعل|ماذا يمكنك ان تفعل|ما هي قدراتك|ما هو دورك|انت مين|مين انت|ما عملك|ما وظيفتك)$"),
    re.compile(r"^(من صنعك|من طورك|ما هي منصه ماستري|ما هو ماستري|ما هو نموذج الذكاء الاصطناعي.*|ما هو الموديل.*|اي نموذج تستخدم.*|ما هو النموذج المستخدم.*|هل انت شات جي بي تي.*)$"),
]

# 4. Gratitude / Thanks
_GRATITUDE_PATTERNS = [
    re.compile(r"^(thank\s+you|thanks|thanks\s+a\s+lot|thank\s+you\s+very\s+much|many\s+thanks|appreciate\s+it|thank\s+u|thx)$", re.IGNORECASE),
    re.compile(r"^(great\s+job|awesome|perfect|excellent|well\s+done|good\s+job)$", re.IGNORECASE),
    # Arabic gratitude
    re.compile(r"^(شكرا|شكرا جزيلا|الف شكر|مشكور|تسلم|جزاك الله خيرا|جزاك الله خير|بارك الله فيك|يعطيك العافيه|الله يعطيك العافيه|شكرا لك|شكرا ليك)$"),
    re.compile(r"^(ممتاز|رائع|احسنت|عاش|تسلم ايدك|الله يبارك فيك)$"),
]

# 5. Farewells / Goodbye
_FAREWELL_PATTERNS = [
    re.compile(r"^(goodbye|bye|bye\s+bye|see\s+you|see\s+you\s+later|see\s+ya|have\s+a\s+nice\s+day|have\s+a\s+good\s+day|take\s+care|farewell)$", re.IGNORECASE),
    # Arabic farewells
    re.compile(r"^(مع السلامه|باي|الى اللقاء|في امان الله|سلام|تصبح على خير|يومك سعيد|مع الف سلامه)$"),
]

# 6. User Identity Inquiries (e.g. "what is my name", "who am I", "what is my role")
_USER_IDENTITY_PATTERNS = [
    re.compile(r"^(what\s+is\s+my\s+(name|role)|whats\s+my\s+(name|role)|who\s+am\s+i|what\s+is\s+my\s+name\s+and\s+(my\s+)?role|do\s+you\s+know\s+my\s+(name|role)|tell\s+me\s+my\s+(name|role))(\s+(here|in\s+this\s+system|to\s+you))?$", re.IGNORECASE),
    # Arabic
    re.compile(r"^(ما هو اسمي|ما اسمي|من انا|ما هو دوري|ما دوري|هل تعرف اسمي|شو اسمي|ايش اسمي|تعرف اسمي)(\s+(هنا|في\s+المنصة|معك))?$"),
]

# Course keywords that indicate an academic question rather than conversational chitchat
_COURSE_CONTEXT_KEYWORDS = {
    "session", "module", "material", "materials", "syllabus", "course", "lesson",
    "assignment", "exercise", "slide", "slides", "chapter", "lecture",
    "مادة", "مواد", "جلسة", "وحدة", "درس", "واجب", "سلايد", "فصل", "محاضرة"
}


# ---------------------------------------------------------------------------
# Deterministic Responses
# ---------------------------------------------------------------------------

_RESPONSES = {
    "greeting_en": "Hello! 👋 I'm your Mastery educational AI assistant. How can I help you with your course materials today?",
    "greeting_ar": "أهلاً بك! 👋 أنا مساعدك التعليمي في منصة Mastery. كيف يمكنني مساعدتك في دراسة وفهم مقرراتك اليوم؟",

    "wellbeing_en": "I'm doing great, thank you for asking! 😊 I'm ready to help you explore and understand your course lessons, concepts, and exercises. What topic are you working on?",
    "wellbeing_ar": "أنا بخير والحمد لله، شكراً لسؤالك! 😊 أنا جاهز لمساعدتك في شرح دروسك وتوضيح المفاهيم والتمارين. ما هو الموضوع الذي تود دراسته اليوم؟",

    "identity_en": "I am Mastery's dedicated Educational AI Assistant! 🎓\n\nI am here to help you:\n• Understand and clarify concepts from your unlocked course materials.\n• Generate practice questions and low-stakes quizzes.\n• Explain coding and theoretical assignments step by step.\n\nHow can I support your learning today?",
    "identity_ar": "أنا المساعد التعليمي الذكي لمنصة Mastery! 🎓\n\nأنا هنا لمساعدتك في:\n• شرح وتوضيح المفاهيم من مقرراتك الدراسية المتاحة.\n• توليد أسئلة تدريبية واختبارات قصيرة.\n• توضيح الأكواد البرمجية والتطبيقات العملية خطوة بخطوة.\n\nكيف يمكنني مساعدتك في دراستك اليوم؟",

    "user_identity_en": "I don't have access to your personal name, but I am your dedicated Mastery educational AI assistant! How can I help you with your studies today?",
    "user_identity_ar": "ليس لدي وصول إلى اسمك الشخصي، لكني مساعدك التعليمي في منصة Mastery! كيف يمكنني مساعدتك في دراستك اليوم؟",

    "gratitude_en": "You're very welcome! 🌟 I'm always here to support your learning journey. Let me know if you have any more questions about your course materials!",
    "gratitude_ar": "العفو، على الرحب والسعة! 🌟 أنا هنا دائماً لمساعدتك في مسيرتك التعليمية. أخبرني إذا كان لديك أي استفسار آخر في مقرراتك!",

    "farewell_en": "Goodbye! 👋 Keep up the great work and best of luck with your studies! Feel free to reach out anytime you need assistance.",
    "farewell_ar": "مع السلامة! 👋 نتمنى لك كل التوفيق والنجاح في دراستك. يمكنك العودة والسؤال في أي وقت تحتاج فيه إلى مساعدة!",
}


def _is_arabic(text: str) -> bool:
    """Check if the string contains Arabic characters."""
    return bool(re.search(r"[\u0600-\u06FF]", text))


def is_arabic(text: str) -> bool:
    """Public wrapper — used by other modules (e.g. the generation language directive)."""
    return _is_arabic(text)


# ---------------------------------------------------------------------------
# Public Matcher Function
# ---------------------------------------------------------------------------

def match_chitchat(question: str) -> Optional[str]:
    """
    Evaluate if a user question is an everyday conversational chitchat query.
    
    Returns:
        A ready-to-display friendly answer string if matched, or None if it is a
        course-related or general inquiry requiring RAG/LLM processing.
    """
    if not question:
        return None

    normalized = _normalize_text(question)
    if not normalized:
        return None

    # If the question contains course keywords, treat it as a course inquiry
    words = set(normalized.split())
    if words.intersection(_COURSE_CONTEXT_KEYWORDS):
        return None

    is_ar = _is_arabic(question)

    # 1. Greetings
    for pattern in _GREETING_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["greeting_ar"] if is_ar else _RESPONSES["greeting_en"]

    # 2. Well-being
    for pattern in _WELLBEING_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["wellbeing_ar"] if is_ar else _RESPONSES["wellbeing_en"]

    # 3. Bot Identity / Capabilities
    for pattern in _IDENTITY_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["identity_ar"] if is_ar else _RESPONSES["identity_en"]

    # 4. User Identity ("what is my name", "who am I")
    for pattern in _USER_IDENTITY_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["user_identity_ar"] if is_ar else _RESPONSES["user_identity_en"]

    # 5. Gratitude
    for pattern in _GRATITUDE_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["gratitude_ar"] if is_ar else _RESPONSES["gratitude_en"]

    # 6. Farewells
    for pattern in _FAREWELL_PATTERNS:
        if pattern.match(normalized):
            return _RESPONSES["farewell_ar"] if is_ar else _RESPONSES["farewell_en"]

    return None


# ---------------------------------------------------------------------------
# Conversation Recall ("what was my last message?")
#
# These questions are NOT chitchat: they ask about the conversation itself and
# must be answered from stored thread history. Detecting them deterministically
# lets the gatekeeper answer with 0 LLM tokens instead of the L2 classifier,
# which otherwise deflects them with its identity template.
# ---------------------------------------------------------------------------

# Matched against _normalize_text output, so Arabic patterns are written in
# normalized form (alef variants folded to ا, ة folded to ه).
_RECALL_PATTERNS = [
    # what/which was/is my/the [very] last|first|previous message|question
    re.compile(r"\b(?:what|which)\s+(?:was|is|were)\s+(?:my|the)\s+(?:very\s+)?(?:last|first|previous|latest|earliest)\s+(?:message|question|prompt|query)\b", re.IGNORECASE),
    # tell/show/repeat/read/quote me my/the last|first message|question
    re.compile(r"\b(?:tell|show|repeat|read|quote)\s+(?:me\s+)?(?:my|the|that)\s+(?:very\s+)?(?:last|first|previous|latest|earliest)\s+(?:message|question|prompt|query)\b", re.IGNORECASE),
    # bare noun-phrase: "my last message" / "the first question"
    re.compile(r"^(?:my|the)\s+(?:very\s+)?(?:last|first|previous|latest|earliest)\s+(?:message|question|prompt|query)$", re.IGNORECASE),
    # what did i ask/say/send/write/type
    re.compile(r"\bwhat\s+did\s+i\s+(?:ask|say|send|write|type)\b", re.IGNORECASE),
    # what did you say/reply/answer/respond
    re.compile(r"\bwhat\s+did\s+you\s+(?:say|reply|answer|respond)\b", re.IGNORECASE),
    # repeat your/that/the [last] reply|answer|response
    re.compile(r"\brepeat\s+(?:your|the|that)\s+(?:last\s+)?(?:reply|answer|response|message)\b", re.IGNORECASE),
    # where did we leave off
    re.compile(r"\bwhere\s+(?:did\s+we|were\s+we)\s+(?:leave|stop|end)(?:\s+off)?\b", re.IGNORECASE),
    # Arabic: ما رسالتي / ما كانت رسالتي / ايه اخر رساله / اول رساله ...
    re.compile(r"\b(?:ما|ايه|شو|ايش)\s*(?:كانت|هي)?\s*(?:رسالتي|اسئلتي|سؤالي|الرساله|اخر\s*رساله|اول\s*رساله)\b"),
    re.compile(r"\b(?:اخر|الاخيره)\s*(?:رساله|سؤال)\b"),
    re.compile(r"\b(?:اول|الاولى)\s*(?:رساله|سؤال)\b"),
    # Arabic: ماذا سالت / ايه قلت / ماذا كتبت
    re.compile(r"\b(?:ماذا|ايه|ايش)\s*(?:سالت|قلت|كتبت)\b"),
    # Arabic: فين توقفنا / اين وصلنا
    re.compile(r"\b(?:فين|اين|وين)\s*(?:توقفنا|وصلنا|انتهينا)\b"),
    # Arabic: كرر اخر رد / اعد الاجابه
    re.compile(r"\b(?:كرر|اعيد)\s*(?:اخر\s*)?(?:رد|اجابه|رساله)\b"),
    # Contracted/bare forms post-normalization: "whats last message", "what last message"
    re.compile(r"\b(?:what|which)s?\s+(?:(?:my|the)\s+)?(?:very\s+)?(?:last|first|previous|latest|earliest)\s+(?:message|question|prompt|query)\b", re.IGNORECASE),
    # Bare "what is/was my message|question" (no position word -> means the latest)
    re.compile(r"\b(?:what|which)\s+(?:was|is|were)\s+(?:my|the)\s+(?:message|question|prompt|query)\b", re.IGNORECASE),
    # Relative position: "my message after it/that", "the question after that"
    re.compile(r"\b(?:my|the)\s+(?:message|question)\s+after\s+(?:it|that|this|the\s+last)\b", re.IGNORECASE),
]

_RECALL_EMPTY_EN = "This is the start of our conversation — I don't have any earlier messages yet."
_RECALL_EMPTY_AR = "هذه بداية محادثتنا — لا توجد رسائل سابقة بعد."
_RECALL_NO_REPLY_EN = "I hadn't replied to that yet."
_RECALL_NO_REPLY_AR = "لم أرد على ذلك بعد."


# Leading markdown decoration in quoted replies: inside a prose sentence the
# frontend renderer can't turn "### Title" into a heading (it's no longer at
# line start), so the hashes would print literally. Strip them from quotes.
_LEADING_HEADING_RE = re.compile(r"^(?:\s*#{1,6}\s*)+")


def _recall_truncate(text: str, limit: int) -> str:
    """Collapse whitespace, drop leading heading markers, cap quoted length."""
    collapsed = " ".join(str(text or "").split())
    collapsed = _LEADING_HEADING_RE.sub("", collapsed).strip()
    if len(collapsed) <= limit:
        return collapsed
    return collapsed[:limit].rstrip() + "…"


def match_recall(question: str) -> Optional[tuple[str, str]]:
    """
    Detect conversation-recall questions ("what was my last message").

    Returns (position, kind) where position is 'last'|'first' and kind is
    'message'|'question'|'reply', or None when the question is not a recall.
    Course-keyword questions and long questions are never recall — that keeps
    material questions ('what was the last session about') on the RAG path.
    """
    if not question:
        return None

    normalized = _normalize_text(question)
    if not normalized:
        return None

    # A recall question is short and never about course content.
    words = set(normalized.split())
    if words.intersection(_COURSE_CONTEXT_KEYWORDS):
        return None
    if len(words) > 8:
        return None

    for pattern in _RECALL_PATTERNS:
        if pattern.search(normalized):
            if re.search(r"\b(?:message|question)\s+after\s+(?:it|that|this)\b", normalized):
                position = "after"
            elif re.search(r"\b(?:first|earliest|اول|الاولى|الاول)\b", normalized):
                position = "first"
            else:
                position = "last"
            if re.search(r"\bwhat\s+did\s+you\s+(?:say|reply|answer|respond)\b", normalized) or re.search(r"\b(?:reply|answer|response|رد|اجابه)\b", normalized):
                kind = "reply"
            elif re.search(r"\b(?:question|prompt|query|سؤال|اسئله)\b", normalized):
                kind = "question"
            else:
                kind = "message"
            return (position, kind)

    return None


def compose_recall_answer(recall: tuple[str, str], turn: Optional[dict], question: str) -> str:
    """
    Build the recall reply from a stored turn ({'user', 'assistant'} dict).

    Quotes the student's own words back — nothing is generated — so the answer
    cannot hallucinate. Arabic detection runs off the original question.
    """
    position, kind = recall
    arabic = _is_arabic(question)

    # Relative position: "the message after my last one" is the turn currently
    # being typed — not stored yet — so answer with the message just sent.
    if position == "after":
        current = _recall_truncate(question or "", 220)
        if arabic:
            return f"الرسالة التي بعد رسالتك الأخيرة هي التي أرسلتها الآن: “{current}”"
        return f"The message after your last one is the one you just sent: “{current}”"

    if not turn:
        return _RECALL_EMPTY_AR if arabic else _RECALL_EMPTY_EN

    user_text = _recall_truncate(turn.get("user") or "", 220)
    assistant_text = _recall_truncate(turn.get("assistant") or "", 300)
    pos_word = "الأولى" if (arabic and position == "first") else ("الأخيرة" if arabic else ("first" if position == "first" else "last"))

    if kind == "reply":
        if not assistant_text:
            return _RECALL_NO_REPLY_AR if arabic else _RECALL_NO_REPLY_EN
        if arabic:
            return f"ردي {pos_word} كان: “{assistant_text}”"
        return f"My {pos_word} reply was: “{assistant_text}”"

    if arabic:
        label = "سؤالك" if kind == "question" else "رسالتك"
        answer = f"{label} {pos_word} كانت: “{user_text}”"
        if assistant_text:
            answer += f"\n\nوكان ردي: “{assistant_text}”"
        return answer

    label = "question" if kind == "question" else "message"
    answer = f"Your {pos_word} {label} was: “{user_text}”"
    if assistant_text:
        answer += f"\n\nAnd I replied: “{assistant_text}”"
    else:
        answer += "\n\n(I hadn't replied to that yet.)"
    return answer


# ---------------------------------------------------------------------------
# Bare continuation requests ("explain more" / "اشرحلى اكتتر؟")
# ---------------------------------------------------------------------------

# Tolerant Arabic "more" token: covers the correct spellings (اكتر / اكثر)
# and the common transposed-lam typo (اكتلر) observed in production.
_AR_MORE = r"(?:ا(ك)?(ت|ث)(ل)?ر|كتير|زياده)"

_CONTINUATION_PATTERNS = [
    # English — anchored, so phrases that carry their own topic
    # ("explain more about transformers") never match and reach the L2
    # classifier intact.
    re.compile(r"^(can|could|would|will)\s+you\s+(please\s+)?(explain|elaborate|expand|clarify|describe)\s*(it|that|this|them)?\s*(more|further|again|in\s+more\s+detail|deeper|some\s+more)?\s*(please\s*)?$", re.IGNORECASE),
    re.compile(r"^(please\s+)?(explain|elaborate|expand|clarify|describe)\s*(it|that|this|them)?\s*(more|further|again|in\s+more\s+detail|deeper|some\s+more)?\s*(please\s*)?$", re.IGNORECASE),
    re.compile(r"^(tell|talk)\s+me\s+more(\s+about\s+(it|that|this|them))?$", re.IGNORECASE),
    re.compile(r"^(more|more\s+details?|more\s+info(rmation)?|further\s+details?)(\s+please)?$", re.IGNORECASE),
    re.compile(r"^(go\s+on|continue|keep\s+going|keep\s+on|carry\s+on|what\s+else|anything\s+else|and\s+then|say\s+more|give\s+me\s+more|i\s+(need|want)\s+more(\s+details?)?)(\s+please)?$", re.IGNORECASE),
    re.compile(r"^(more\s+in\s+(depth|detail)|in\s+more\s+(depth|detail)|deeper)$", re.IGNORECASE),
    # Arabic (post-normalization: أإآ -> ا, ة -> ه, diacritics stripped)
    re.compile(rf"^(اشرح|وضح|فسر)\s*(لى|لي)?\s*({_AR_MORE}|تاني|مره تانيه|بوضوح)?$"),
    re.compile(rf"^(زودني|زود|زيدني|زيد)\s*(ني)?\s*({_AR_MORE})?$"),
    re.compile(rf"^(كمل|اكمل|واصل|دخل)(\s+({_AR_MORE}))?$"),
    re.compile(rf"^(عايز|عاوز|ابغى|ابي|اريد|بدي)\s+({_AR_MORE}|تفاصيل|معلومات)(\s+({_AR_MORE}))?$"),
    re.compile(rf"^(تفاصيل|معلومات)\s+({_AR_MORE})$"),
    re.compile(rf"^({_AR_MORE})$"),
    re.compile(r"^(ايه بعد كده|وبعدين|و بعدين|طيب و بعدين|طيب بعدين)$"),
]


def match_continuation(question: str) -> bool:
    """
    Detect a BARE continuation request ("explain more", "اشرحلى اكتلر؟").

    Bare continuations carry no topic of their own — they mean "keep going on
    whatever we were just discussing". Anchored patterns plus a word cap keep
    topic-bearing phrases ("explain more about transformers") unmatched so
    they reach the L2 classifier intact.
    """
    if not question:
        return False
    normalized = _normalize_text(question)
    if not normalized:
        return False
    if len(normalized.split()) > 8:
        return False
    return any(pattern.search(normalized) for pattern in _CONTINUATION_PATTERNS)
