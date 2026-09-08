// Mastery RAG Web Application Frontend Logic

document.addEventListener('DOMContentLoaded', () => {
  setupTabs();
  setupChat();
  setupIngestion();
});

// Tab Switching
function setupTabs() {
  const tabs = document.querySelectorAll('.tab-btn');
  const contents = document.querySelectorAll('.tab-content');

  tabs.forEach(tab => {
    tab.addEventListener('click', () => {
      tabs.forEach(t => t.classList.remove('active'));
      contents.forEach(c => c.classList.remove('active'));

      tab.classList.add('active');
      const targetId = tab.getAttribute('data-tab');
      document.getElementById(targetId).classList.add('active');
    });
  });
}

// Active Chat State
let activeThreadId = generateThreadId();

function generateThreadId() {
  return 'thread_' + Math.random().toString(36).substring(2, 9);
}

// Student Chat Logic
function setupChat() {
  const chatForm = document.getElementById('chat-form');
  const chatInput = document.getElementById('chat-input');
  const chatMessages = document.getElementById('chat-messages');
  const studentIdInput = document.getElementById('student-id');
  const groupIdInput = document.getElementById('group-id');
  const diplomaIdInput = document.getElementById('diploma-id');
  const sendBtn = document.getElementById('send-btn');
  const btnNewChat = document.getElementById('btn-new-chat');

  // Initial load of threads
  loadThreads();

  // Student ID or Group ID change → reload threads
  studentIdInput.addEventListener('change', () => loadThreads());
  if (groupIdInput) groupIdInput.addEventListener('change', () => loadThreads());

  // "+ New Chat" Button Handler
  btnNewChat.addEventListener('click', () => {
    activeThreadId = generateThreadId();
    chatMessages.innerHTML = `
      <div class="chat-bubble assistant">
        👋 Started a <strong>New Conversation</strong>!<br><br>
        Ask me anything about your course material!
      </div>
    `;
    loadThreads();
    chatInput.focus();
  });

  chatForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const message = chatInput.value.trim();
    if (!message) return;

    const studentId = studentIdInput.value.trim() || 'student_001';
    const groupId = (groupIdInput ? groupIdInput.value.trim() : '') || 'group_001';
    const diplomaId = (diplomaIdInput ? diplomaIdInput.value.trim() : '') || 'ai_mastery';

    // Append User Message
    appendMessage('user', message);
    chatInput.value = '';
    sendBtn.disabled = true;

    // Append Typing Indicator
    const typingIndicator = appendTypingIndicator();

    try {
      const response = await fetch('/chat', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          student_id: studentId,
          thread_id: activeThreadId,
          group_id: groupId,
          diploma_id: diplomaId,
          message: message
        })
      });

      typingIndicator.remove();

      if (!response.ok) {
        const errorData = await response.json();
        appendMessage('assistant', `⚠️ Error: ${errorData.detail || 'Failed to communicate with assistant.'}`);
      } else {
        const data = await response.json();
        if (!data.authorized) {
          appendRefusalMessage(data.answer, data.refusal_category);
        } else {
          appendMessage('assistant', data.answer, data.cited_material_ids);
        }
        // Refresh sidebar thread list
        loadThreads();
      }
    } catch (err) {
      typingIndicator.remove();
      appendMessage('assistant', `⚠️ Network error: ${err.message}`);
    } finally {
      sendBtn.disabled = false;
      chatMessages.scrollTop = chatMessages.scrollHeight;
      chatInput.focus();
    }
  });
}

// Load Threads for Sidebar
async function loadThreads() {
  const studentId = document.getElementById('student-id').value.trim() || 'student_001';
  const groupIdEl = document.getElementById('group-id');
  const groupId = (groupIdEl ? groupIdEl.value.trim() : '') || 'group_001';
  const threadList = document.getElementById('thread-list');

  try {
    const res = await fetch(`/chat/threads?student_id=${encodeURIComponent(studentId)}&group_id=${encodeURIComponent(groupId)}`);
    if (!res.ok) return;

    const data = await res.json();
    threadList.innerHTML = '';

    if (!data.threads || data.threads.length === 0) {
      threadList.innerHTML = '<div style="font-size: 0.8rem; color: var(--text-muted); padding: 0.5rem;">No previous chats found</div>';
      return;
    }

    data.threads.forEach(t => {
      const item = document.createElement('div');
      item.classList.add('thread-item');
      if (t.thread_id === activeThreadId) {
        item.classList.add('active');
      }

      let formattedDate = '';
      if (t.created_at) {
        try {
          const raw = t.created_at;
          const utcNormalized = (raw.endsWith('Z') || raw.includes('+')) ? raw : raw + 'Z';
          const d = new Date(utcNormalized);
          if (!isNaN(d.getTime())) {
            formattedDate = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
          }
        } catch (e) {
          formattedDate = '';
        }
      }

      item.innerHTML = `
        <div class="thread-preview">${escapeHtml(t.preview)}</div>
        <div class="thread-date">${formattedDate}</div>
      `;

      item.addEventListener('click', () => selectThread(t.thread_id));
      threadList.appendChild(item);
    });
  } catch (err) {
    console.error('Failed to load threads:', err);
  }
}

// Select and load a past thread
async function selectThread(threadId) {
  activeThreadId = threadId;
  const chatMessages = document.getElementById('chat-messages');
  chatMessages.innerHTML = '<div style="color: var(--text-muted); padding: 1rem;">Loading conversation history...</div>';

  try {
    const res = await fetch(`/chat/history?thread_id=${encodeURIComponent(threadId)}`);
    if (!res.ok) throw new Error('Failed to load thread history');

    const data = await res.json();
    chatMessages.innerHTML = '';

    if (!data.messages || data.messages.length === 0) {
      chatMessages.innerHTML = '<div class="chat-bubble assistant">No messages in this conversation yet.</div>';
      return;
    }

    data.messages.forEach(msg => {
      if (msg.role === 'user') {
        appendMessage('user', msg.content);
      } else if (msg.refusal_category) {
        appendRefusalMessage(msg.content, msg.refusal_category);
      } else {
        appendMessage('assistant', msg.content, msg.cited_material_ids);
      }
    });

    loadThreads();
  } catch (err) {
    chatMessages.innerHTML = `<div class="chat-bubble assistant">⚠️ Error loading thread: ${err.message}</div>`;
  }
}

function renderContent(text, role) {
  if (role === 'assistant' || role === 'refusal') {
    if (typeof text === 'string') {
      // Direct rendering if output was parsed to HTML by backend
      if (/<[a-z][\s\S]*>/i.test(text)) {
        return text;
      }
      if (typeof marked !== 'undefined') {
        try {
          return marked.parse(text);
        } catch (e) {
          console.error('Markdown parse error:', e);
        }
      }
    }
    return text || '';
  }
  return escapeHtml(text).replace(/\n/g, '<br>');
}

function appendMessage(role, text, citations = []) {
  const chatMessages = document.getElementById('chat-messages');
  const bubble = document.createElement('div');
  bubble.classList.add('chat-bubble', role);

  bubble.innerHTML = renderContent(text, role);

  if (citations && citations.length > 0) {
    const citationContainer = document.createElement('div');
    citationContainer.classList.add('citations-container');
    citationContainer.innerHTML = '<span class="citations-title">Sources:</span>';

    citations.forEach(src => {
      const chip = document.createElement('span');
      chip.classList.add('citation-chip');
      chip.textContent = src;
      citationContainer.appendChild(chip);
    });

    bubble.appendChild(citationContainer);
  }

  chatMessages.appendChild(bubble);
  chatMessages.scrollTop = chatMessages.scrollHeight;
}

function appendRefusalMessage(text, category) {
  const chatMessages = document.getElementById('chat-messages');
  const bubble = document.createElement('div');
  bubble.classList.add('chat-bubble', 'refusal');

  const tag = document.createElement('span');
  tag.classList.add('refusal-tag');
  tag.textContent = `Security Block: ${category || 'Policy Violation'}`;

  const content = document.createElement('div');
  content.innerHTML = renderContent(text, 'refusal');

  bubble.appendChild(tag);
  bubble.appendChild(content);

  chatMessages.appendChild(bubble);
  chatMessages.scrollTop = chatMessages.scrollHeight;
}

function appendTypingIndicator() {
  const chatMessages = document.getElementById('chat-messages');
  const bubble = document.createElement('div');
  bubble.classList.add('chat-bubble', 'assistant');
  bubble.innerHTML = '<span style="color: var(--text-muted); font-size: 0.85rem;">⏳ Generating answer...</span>';
  chatMessages.appendChild(bubble);
  chatMessages.scrollTop = chatMessages.scrollHeight;
  return bubble;
}

// Admin Ingestion Form Logic
function setupIngestion() {
  const ingestForm = document.getElementById('ingest-form');
  const ingestSubmitBtn = document.getElementById('ingest-submit');
  const folderInput = document.getElementById('folder-input');
  const dropZone = document.getElementById('drop-zone');
  const folderInfo = document.getElementById('selected-folder-info');

  const SUPPORTED_EXTENSIONS = new Set([
    '.pdf', '.pptx', '.ppt', '.ipynb',
    '.py', '.java', '.cpp', '.c', '.h', '.hpp', '.cs', '.js', '.ts',
    '.jsx', '.tsx', '.go', '.rs', '.sh', '.kt', '.swift', '.php', '.rb',
    '.sql', '.html', '.css',
    '.txt', '.md', '.markdown', '.rst', '.json', '.yaml', '.yml', '.xml',
    '.csv', '.ini', '.conf'
  ]);

  function isSupportedFile(file) {
    if (!file || !file.name) return false;
    const name = file.name;
    if (name.startsWith('.')) return false; // Skip hidden/system files (.DS_Store, .git)
    const ext = name.includes('.') ? '.' + name.split('.').pop().toLowerCase() : '';
    return SUPPORTED_EXTENSIONS.has(ext);
  }

  let selectedFiles = [];
  let skippedFilesSet = new Set();

  // Folder File Input Change (cleanly replaces selection on new folder choose)
  folderInput.addEventListener('change', (e) => {
    if (e.target.files && e.target.files.length > 0) {
      selectedFiles = [];
      skippedFilesSet.clear();
      const newFiles = Array.from(e.target.files);

      newFiles.forEach(f => {
        const pathKey = f.webkitRelativePath || f.name;
        if (isSupportedFile(f)) {
          selectedFiles.push(f);
        } else {
          skippedFilesSet.add(pathKey);
        }
      });

      displayFolderInfo(selectedFiles, skippedFilesSet.size);
    }
  });

  // Drag and Drop Events
  dropZone.addEventListener('dragover', (e) => {
    e.preventDefault();
    dropZone.classList.add('dragover');
  });

  dropZone.addEventListener('dragleave', () => {
    dropZone.classList.remove('dragover');
  });

  dropZone.addEventListener('drop', async (e) => {
    e.preventDefault();
    dropZone.classList.remove('dragover');

    if (e.dataTransfer.items) {
      selectedFiles = [];
      skippedFilesSet.clear();
      const droppedFiles = [];
      const items = e.dataTransfer.items;

      for (let i = 0; i < items.length; i++) {
        const item = items[i].webkitGetAsEntry();
        if (item) {
          await scanFiles(item, '', droppedFiles);
        }
      }

      if (droppedFiles.length > 0) {
        droppedFiles.forEach(f => {
          const pathKey = f.webkitRelativePath || f.name;
          if (isSupportedFile(f)) {
            selectedFiles.push(f);
          } else {
            skippedFilesSet.add(pathKey);
          }
        });

        displayFolderInfo(selectedFiles, skippedFilesSet.size);
      }
    }
  });

  function displayFolderInfo(files, skipped = 0) {
    if (!files || files.length === 0) {
      folderInfo.style.display = 'none';
      return;
    }
    const folders = new Set();
    files.forEach(f => {
      if (f.webkitRelativePath) {
        folders.add(f.webkitRelativePath.split('/')[0]);
      }
    });
    const folderCount = folders.size || 1;
    const folderNames = Array.from(folders).slice(0, 4).join(', ') + (folders.size > 4 ? ` +${folders.size - 4} more` : '');
    
    const skippedBadge = skipped > 0 
      ? `<div style="font-size: 0.75rem; color: #fbbf24; margin-top: 0.25rem;">⚠️ Filtered out ${skipped} unsupported file(s) (videos, archives, hidden files) before upload.</div>` 
      : '';

    folderInfo.style.display = 'block';
    folderInfo.innerHTML = `
      <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem;">
        <div>
          <span>📂 <strong>${folderCount} Folder(s) Selected:</strong> ${escapeHtml(folderNames)} (<strong style="color: #6ee7b7;">${files.length} supported files</strong> ready)</span>
          ${skippedBadge}
        </div>
        <button type="button" id="btn-clear-selection" style="background: rgba(239, 68, 68, 0.2); border: 1px solid rgba(239, 68, 68, 0.4); color: #f87171; border-radius: 4px; padding: 2px 8px; font-size: 0.75rem; cursor: pointer; flex-shrink: 0;">✕ Clear</button>
      </div>
    `;

    const clearBtn = document.getElementById('btn-clear-selection');
    if (clearBtn) {
      clearBtn.onclick = () => {
        selectedFiles = [];
        skippedFilesSet.clear();
        folderInput.value = '';
        folderInfo.style.display = 'none';
      };
    }
  }

  const ingestCancelBtn = document.getElementById('ingest-cancel');
  let currentUploadController = null;

  if (ingestCancelBtn) {
    ingestCancelBtn.addEventListener('click', () => {
      if (currentUploadController) {
        currentUploadController.abort();
        currentUploadController = null;
        logAdmin('🛑 Upload and ingestion stopped by user.\n');
        indexingBadge.textContent = '🛑 Stopped by user.';
        ingestCancelBtn.style.display = 'none';
        ingestSubmitBtn.disabled = false;
      }
    });
  }

  // Submit Handler
  ingestForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    const diplomaId = document.getElementById('ingest-diploma').value.trim() || 'ai_mastery';
    const forceReindex = document.getElementById('ingest-force').checked;
    const path = document.getElementById('ingest-path').value.trim();

    // Progress DOM Elements
    const uploadContainer = document.getElementById('upload-progress-container');
    const uploadBar = document.getElementById('upload-progress-bar');
    const uploadText = document.getElementById('upload-progress-text');
    const scannedContainer = document.getElementById('scanned-files-container');
    const scannedList = document.getElementById('scanned-files-list');
    const scannedCount = document.getElementById('scanned-files-count');
    const indexingContainer = document.getElementById('indexing-progress-container');
    const indexingBar = document.getElementById('indexing-progress-bar');
    const indexingText = document.getElementById('indexing-progress-text');
    const indexingBadge = document.getElementById('indexing-file-badge');

    currentUploadController = new AbortController();
    ingestSubmitBtn.disabled = true;
    if (ingestCancelBtn) ingestCancelBtn.style.display = 'inline-block';

    // Reset progress UI
    uploadContainer.style.display = 'block';
    uploadBar.style.width = '0%';
    uploadText.textContent = '0%';

    scannedContainer.style.display = 'none';
    scannedList.innerHTML = '';

    indexingContainer.style.display = 'none';
    indexingBar.style.width = '0%';
    indexingText.textContent = '0%';
    indexingBadge.textContent = 'Initializing indexer...';

    // Check if browser folder upload is active
    if (selectedFiles.length > 0) {
      logAdmin(`🚀 Uploading ${selectedFiles.length} files from browser...\nDiploma: ${diplomaId}\nForce Reindex: ${forceReindex}\n`);

      const formData = new FormData();
      formData.append('diploma_id', diplomaId);
      formData.append('force_reindex', forceReindex);

      selectedFiles.forEach(file => {
        formData.append('files', file);
        formData.append('relative_paths', file.webkitRelativePath || file.name);
      });

      try {
        // Use Fetch with ReadableStream for SSE events and abort signal
        const response = await fetch('/ingest/upload/stream', {
          method: 'POST',
          body: formData,
          signal: currentUploadController.signal
        });

        if (!response.ok) {
          throw new Error(`Upload failed with status ${response.status}`);
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let buffer = '';

        while (true) {
          const { done, value } = await reader.read();
          if (done) break;

          buffer += decoder.decode(value, { stream: true });
          const lines = buffer.split('\n\n');
          buffer = lines.pop(); // Keep incomplete chunk in buffer

          for (const line of lines) {
            if (line.startsWith('data: ')) {
              try {
                const data = JSON.parse(line.slice(6));

                if (data.stage === 'upload_complete') {
                  uploadBar.style.width = '100%';
                  uploadText.textContent = '100%';
                  logAdmin(`✅ Stage 1 Complete: File transfer finished.\n`);
                } else if (data.stage === 'files_scanned') {
                  scannedContainer.style.display = 'block';
                  scannedCount.textContent = data.total_files;
                  scannedList.innerHTML = data.files.map(f => {
                    const ext = f.split('.').pop().toLowerCase();
                    return `<div style="font-size: 0.78rem; background: rgba(255,255,255,0.05); padding: 0.35rem 0.6rem; border-radius: 6px; display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; min-width: 0; border: 1px solid rgba(255,255,255,0.08);">
                              <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; flex: 1; font-family: monospace; color: #e2e8f0;" title="${escapeHtml(f)}">📄 ${escapeHtml(f)}</span>
                              <span style="font-size: 0.65rem; background: #3b82f6; color: white; padding: 0.15rem 0.4rem; border-radius: 4px; font-weight: 600; text-transform: uppercase; flex-shrink: 0; user-select: none;">${ext}</span>
                            </div>`;
                  }).join('');
                  logAdmin(`📂 Stage 2 Discovered: ${data.total_files} course files ready for indexing.\n`);
                } else if (data.stage === 'indexing') {
                  indexingContainer.style.display = 'block';
                  indexingBar.style.width = `${data.percent}%`;
                  indexingText.textContent = `${data.percent}%`;
                  indexingBadge.textContent = `[${data.processed}/${data.total}] (${data.percent}%) Ingesting: ${data.file}`;
                } else if (data.stage === 'completed') {
                  indexingBar.style.width = '100%';
                  indexingText.textContent = '100%';
                  indexingBadge.textContent = `✅ Indexing finished! ${data.indexed_chunks} chunks indexed across ${data.total_files} files.`;
                  logAdmin(`✅ COURSE INGESTION COMPLETE!\n` +
                           `• Total Files: ${data.total_files}\n` +
                           `• Total Chunks Indexed: ${data.indexed_chunks}\n` +
                           `• Skipped: ${data.skipped} | Failed: ${data.failed}\n`);
                  selectedFiles = [];
                  skippedFilesSet.clear();
                  folderInput.value = '';
                  folderInfo.style.display = 'none';
                } else if (data.stage === 'error') {
                  logAdmin(`❌ INGESTION ERROR: ${data.message}\n`);
                }
              } catch (err) {
                console.error("Failed to parse SSE event:", err);
              }
            }
          }
        }

      } catch (err) {
        if (err.name === 'AbortError') {
          logAdmin(`🛑 Ingestion stream cancelled by user.\n`);
        } else {
          logAdmin(`❌ Network/Stream Error: ${err.message}\n`);
        }
      } finally {
        ingestSubmitBtn.disabled = false;
        if (ingestCancelBtn) ingestCancelBtn.style.display = 'none';
        currentUploadController = null;
      }

    } else if (path) {
      // Local path ingestion fallback
      logAdmin(`🚀 Starting Ingestion from local path...\nPath: ${path}\nDiploma: ${diplomaId}\nForce Reindex: ${forceReindex}\n`);

      try {
        const response = await fetch('/ingest', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            path: path,
            diploma_id: diplomaId,
            force_reindex: forceReindex
          }),
          signal: currentUploadController.signal
        });

        const data = await response.json();

        if (response.ok && data.success) {
          logAdmin(`✅ INGESTION SUCCESSFUL!\n` +
                   `• Total Files Seen: ${data.total_files}\n` +
                   `• Total Chunks Indexed: ${data.total_chunks}\n` +
                   `• Skipped Files: ${data.skipped_files ? data.skipped_files.length : 0}\n` +
                   `• Failed Files: ${data.failed_files ? data.failed_files.length : 0}\n` +
                   `Summary: ${data.message}\n`);
        } else {
          logAdmin(`❌ INGESTION FAILED:\n${data.detail || JSON.stringify(data)}\n`);
        }
      } catch (err) {
        if (err.name === 'AbortError') {
          logAdmin(`🛑 Local ingestion request cancelled by user.\n`);
        } else {
          logAdmin(`❌ Network Error: ${err.message}\n`);
        }
      } finally {
        ingestSubmitBtn.disabled = false;
        if (ingestCancelBtn) ingestCancelBtn.style.display = 'none';
        currentUploadController = null;
      }
    } else {
      alert('Please select a course folder to upload OR enter a local directory path.');
      ingestSubmitBtn.disabled = false;
      if (ingestCancelBtn) ingestCancelBtn.style.display = 'none';
      currentUploadController = null;
    }
  });
}

// Recursive helper for Drag & Drop folder traversal
async function scanFiles(entry, path, files) {
  if (entry.isFile) {
    const file = await new Promise((resolve) => entry.file(resolve));
    Object.defineProperty(file, 'webkitRelativePath', {
      value: path + file.name,
      writable: true,
      configurable: true
    });
    files.push(file);
  } else if (entry.isDirectory) {
    const dirReader = entry.createReader();
    let entries = [];
    let readBatch = await new Promise((resolve) => dirReader.readEntries(resolve));
    while (readBatch.length > 0) {
      entries = entries.concat(readBatch);
      readBatch = await new Promise((resolve) => dirReader.readEntries(resolve));
    }
    for (let i = 0; i < entries.length; i++) {
      await scanFiles(entries[i], path + entry.name + '/', files);
    }
  }
}

function logAdmin(msg) {
  const ingestLog = document.getElementById('ingest-log');
  ingestLog.textContent += `[${new Date().toLocaleTimeString()}] ${msg}\n`;
  ingestLog.scrollTop = ingestLog.scrollHeight;
}

function escapeHtml(str) {
  if (str === null || str === undefined) return '';
  return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
}
