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
    # Remove standard punctuation
    t = re.sub(r"[?!.,;:_\-—~`\"'(){}\[\]/\\*^%$#@!+=<>|]+", " ", t)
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
