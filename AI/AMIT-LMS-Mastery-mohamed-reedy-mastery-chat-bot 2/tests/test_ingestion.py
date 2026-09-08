import pytest
from app.ingestion.models import ParsedDocument, ParsedSection
from app.ingestion.chunker import chunk_document

def test_chunk_document_basic():
    doc = ParsedDocument(
        module_id=1,
        module_name="Test Module",
        session_id="1_1",
        session_name="Test Session",
        source_file="test.pdf",
        file_type="pdf",
        sections=[
            ParsedSection(content="Short line 1", content_type="text"),
            ParsedSection(content="Short line 2", content_type="text")
        ]
    )
    
    chunks = chunk_document(doc, "testhash")
    # They should be merged into one chunk because they are very short (<50 chars)
    assert len(chunks) == 1
    assert "Short line 1\n\nShort line 2" in chunks[0].content
    assert chunks[0].file_hash == "testhash"
    assert chunks[0].chunk_index == 0
    assert chunks[0].metadata['chunk_index'] == 0
    assert chunks[0].metadata['relative_path'] == "Test Module/Test Session/test.pdf"

def test_chunk_document_long():
    long_text = "A" * 5000
    doc = ParsedDocument(
        module_id=1,
        module_name="Test Module",
        session_id="1_1",
        session_name="Test Session",
        source_file="test.pdf",
        file_type="pdf",
        sections=[
            ParsedSection(content=long_text, content_type="text")
        ]
    )
    
    chunks = chunk_document(doc, "testhash")
    # Should be split into 2 chunks
    assert len(chunks) == 2
    assert chunks[0].chunk_index == 0
    assert chunks[1].chunk_index == 1

def test_text_code_loader(tmp_path):
    from app.ingestion.loaders.txt import TextCodeLoader
    loader = TextCodeLoader()
    
    # Test Java file
    java_file = tmp_path / "Main.java"
    java_file.write_text("public class Main {\n    public static void main(String[] args) {\n        System.out.println(\"Hello World\");\n    }\n}")
    sections = loader.load(java_file)
    assert len(sections) == 1
    assert sections[0].content_type == "code"
    assert "public class Main" in sections[0].content

    # Test C++ file
    cpp_file = tmp_path / "app.cpp"
    cpp_file.write_text("#include <iostream>\nint main() { std::cout << \"CPP\"; return 0; }")
    sections_cpp = loader.load(cpp_file)
    assert len(sections_cpp) == 1
    assert sections_cpp[0].content_type == "code"

    # Test JSON file
    json_file = tmp_path / "config.json"
    json_file.write_text('{"app": "Mastery", "version": "1.0"}')
    sections_json = loader.load(json_file)
    assert len(sections_json) == 1
    assert sections_json[0].content_type == "text"

def test_sensitive_file_blocking(tmp_path):
    from app.ingestion.loaders.txt import TextCodeLoader, is_sensitive_file
    loader = TextCodeLoader()

    env_file = tmp_path / ".env"
    env_file.write_text("SECRET_KEY=supersecret123\nDATABASE_PASSWORD=secret")
    assert is_sensitive_file(env_file) is True
    assert len(loader.load(env_file)) == 0

    key_file = tmp_path / "private.key"
    key_file.write_text("-----BEGIN RSA PRIVATE KEY-----")
    assert is_sensitive_file(key_file) is True
    assert len(loader.load(key_file)) == 0

    cred_file = tmp_path / "credentials.txt"
    cred_file.write_text("aws_access_key_id=AKIAIOSFODNN7EXAMPLE")
    assert is_sensitive_file(cred_file) is True
    assert len(loader.load(cred_file)) == 0
