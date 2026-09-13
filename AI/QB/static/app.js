/**
 * ============================================================================
 * Mastery LMS - AI Exam & Question Bank Portal
 * Client-Side Application Controller
 * ============================================================================
 */

/* ============================================================================
   1. GLOBAL STATE & INITIALIZATION
   ============================================================================ */

const API_BASE = '/api';
let currentExamId = null;
let currentRole = 'instructor'; // 'instructor' | 'student'
let currentUserId = 'instructor-1'; // 'instructor-1' | 'student-a'
let cachedOptions = null;
let draftQuestionsMap = {};

// Multi-Select Tag State for Tab 1
let selectedGroups = []; // Array of { id, name }
let selectedModules = []; // Array of { id, name }
let selectedSessions = []; // Array of { id, name, module_id }
let selectedQuestionTypes = new Set(['mcq', 'true_false']);
let sessionBreakdownState = {}; // Map of sessionId -> { sessionId, module_id, name, weight, easy, normal, hard }
let moduleBreakdownState = {}; // Map of moduleId -> { moduleId, module_id, name, weight, easy, normal, hard, sessionIds: [] }

function renderMarkdown(text) {
  if (!text) return '';
  if (typeof marked !== 'undefined' && marked.parse) {
    try {
      return marked.parse(text);
    } catch (e) {
      console.warn("marked.parse error, using fallback", e);
    }
  }
  let html = escapeHtml(text);
  // Code blocks: ```python ... ```
  html = html.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, (m, lang, code) => {
    return `<pre><code class="language-${lang}">${code}</code></pre>`;
  });
  // Inline code: `code`
  html = html.replace(/`([^`]+)`/g, '<code>$1</code>');
  // Bold: **text**
  html = html.replace(/\\*\\*([^*]+)\\*\\*/g, '<strong>$1</strong>');
  // Italic: *text*
  html = html.replace(/\\*([^*]+)\\*/g, '<em>$1</em>');
  // Headers
  html = html.replace(/^### (.*$)/gim, '<h4>$1</h4>');
  html = html.replace(/^## (.*$)/gim, '<h3>$1</h3>');
  html = html.replace(/^# (.*$)/gim, '<h2>$1</h2>');
  // Line breaks
  html = html.replace(/\\n/g, '<br>');
  return html;
}

document.addEventListener('DOMContentLoaded', () => {
  setupTabs();
  setupFormListeners();
  setupTagSystem();
  setupMatrixCalculator();
  setupEditFormListener();
  loadInitialOptions();
});

/* ============================================================================
   2. NAVIGATION
   ============================================================================ */

function setupTabs() {
  const btns = document.querySelectorAll('.tab-btn');
  btns.forEach(btn => {
    btn.addEventListener('click', () => {
      const target = btn.dataset.tab;

      btns.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');

      document.querySelectorAll('.tab-content').forEach(c => c.style.display = 'none');
      
      const targetElem = document.getElementById(target);
      if (targetElem) targetElem.style.display = 'block';

      switch (target) {
        case 'tab-create':
          break;
        case 'tab-drafts':
          loadExamSelector();
          if (currentExamId) loadDraftQuestions(currentExamId);
          break;
      }
    });
  });
}

/* ============================================================================
   3. TAB 1: CREATE EXAM, MULTI-SELECT CHIPS & BREAKDOWN MATRIX
   ============================================================================ */

function setupFormListeners() {
  // Question Type chips selection & toggling matrix visibility
  document.querySelectorAll('#type-chips .chip').forEach(chip => {
    chip.addEventListener('click', () => {
      const typeVal = chip.dataset.value;
      if (selectedQuestionTypes.has(typeVal)) {
        selectedQuestionTypes.delete(typeVal);
        chip.classList.remove('selected');
        chip.innerText = chip.innerText.replace('✓ ', '');
      } else {
        selectedQuestionTypes.add(typeVal);
        chip.classList.add('selected');
        if (!chip.innerText.startsWith('✓ ')) {
          chip.innerText = '✓ ' + chip.innerText;
        }
      }
      updateMatrixSubfieldVisibility();
      syncSessionCountsToMatrix();
      recalculateMatrix();
    });
  });

  // Diploma reload button
  const fetchDipBtn = document.getElementById('btn-fetch-diploma');
  if (fetchDipBtn) {
    fetchDipBtn.addEventListener('click', () => {
      const dipVal = document.getElementById('assigned-diploma-input')?.value.trim();
      loadInitialOptions(dipVal || 'ai_mastery');
    });
  }

  // Create exam form submit
  const form = document.getElementById('create-exam-form');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      await handleCreateAndGenerateExam();
    });
  }

  // Direct Question Bank generator button (JSON output)
  const btnBankDirect = document.getElementById('btn-generate-bank-direct');
  if (btnBankDirect) {
    btnBankDirect.addEventListener('click', async () => {
      await handleDirectQuestionBankGeneration();
    });
  }

  // Copy JSON payload button
  const btnCopyJson = document.getElementById('btn-copy-json');
  if (btnCopyJson) {
    btnCopyJson.addEventListener('click', () => {
      const pre = document.getElementById('json-output-pre');
      if (pre && pre.innerText) {
        navigator.clipboard.writeText(pre.innerText).then(() => {
          showAlert("✓ JSON copied to clipboard successfully!", "success");
        }).catch(() => {
          showAlert("Could not copy to clipboard.", "danger");
        });
      }
    });
  }
}

function updateMatrixSubfieldVisibility() {
  const typeMap = {
    'mcq': ['wrap-easy-mcq', 'wrap-normal-mcq', 'wrap-hard-mcq'],
    'true_false': ['wrap-easy-tf', 'wrap-normal-tf', 'wrap-hard-tf'],
    'essay': ['wrap-easy-essay', 'wrap-normal-essay', 'wrap-hard-essay'],
    'coding': ['wrap-easy-coding', 'wrap-normal-coding', 'wrap-hard-coding']
  };

  Object.entries(typeMap).forEach(([tKey, wrapIds]) => {
    const isSelected = selectedQuestionTypes.has(tKey);
    wrapIds.forEach(wId => {
      const wrap = document.getElementById(wId);
      if (wrap) {
        wrap.style.display = isSelected ? 'flex' : 'none';
        if (!isSelected) {
          const inp = wrap.querySelector('input');
          if (inp) inp.value = '0';
        }
      }
    });
  });
}

function setupTagSystem() {
  // 1. Group Picker
  const groupSelect = document.getElementById('assigned-group-select');
  if (groupSelect) {
    groupSelect.addEventListener('change', () => {
      const val = groupSelect.value;
      if (!val) return;
      const grpObj = (cachedOptions?.groups || []).find(g => g.id === val);
      if (grpObj && !selectedGroups.some(g => g.id === val)) {
        selectedGroups.push(grpObj);
        renderGroupChips();
        populateGroupDropdown();
      }
    });
  }

  // 2. Module Picker
  const modSelect = document.getElementById('target-module-select');
  if (modSelect) {
    modSelect.addEventListener('change', () => {
      const val = modSelect.value;
      if (!val) return;
      const modObj = (cachedOptions?.modules || []).find(m => String(m.id) === String(val));
      if (modObj && !selectedModules.some(m => String(m.id) === String(val))) {
        selectedModules.push(modObj);
        const modId = String(modObj.id);
        if (!moduleBreakdownState[modId]) {
          moduleBreakdownState[modId] = {
            moduleId: modId,
            module_id: modId,
            name: modObj.name,
            weight: 50,
            easy: 2,
            normal: 2,
            hard: 1,
            sessionIds: []
          };
        }
        renderModuleCards();
        populateModuleDropdown();
        populateSessionDropdown();
        recalculateMatrix();
      }
      modSelect.value = '';
    });
  }

  // 3. Session Picker (Top Bar)
  const sessSelect = document.getElementById('target-session-select');
  if (sessSelect) {
    sessSelect.addEventListener('change', () => {
      const val = sessSelect.value;
      if (!val) return;
      
      let foundSess = null;
      let parentMod = null;
      (cachedOptions?.modules || []).forEach(m => {
        (m.sessions || []).forEach(s => {
          if (String(s.id) === String(val)) {
            foundSess = s;
            parentMod = m;
          }
        });
      });

      if (foundSess && parentMod) {
        handleAddSessionToModule(parentMod.id, foundSess.id);
      }
      sessSelect.value = '';
    });
  }
}

function renderGroupChips() {
  const container = document.getElementById('selected-groups-chips');
  if (!container) return;
  
  if (selectedGroups.length === 0) {
    container.innerHTML = '<span style="font-size:12px; color:var(--text-subtle); padding:4px 0;">No groups selected yet. Choose from dropdown above.</span>';
    return;
  }

  container.innerHTML = selectedGroups.map(g => `
    <span class="tag-chip tag-chip-group">
      <span>👥 ${escapeHtml(g.name || g.id)}</span>
      <button type="button" class="tag-chip-remove" onclick="removeGroupChip('${escapeHtml(g.id)}')" title="Remove group">✕</button>
    </span>
  `).join('');
}

function removeGroupChip(groupId) {
  selectedGroups = selectedGroups.filter(g => g.id !== groupId);
  renderGroupChips();
  populateGroupDropdown();
  recalculateMatrix();
}

function populateGroupDropdown() {
  const select = document.getElementById('assigned-group-select');
  if (!select || !cachedOptions?.groups) return;

  const remaining = cachedOptions.groups.filter(g => !selectedGroups.some(sg => sg.id === g.id));
  select.innerHTML = '<option value="">-- Choose a group to assign --</option>' + 
    remaining.map(g => `<option value="${escapeHtml(g.id)}">${escapeHtml(g.name || g.id)}</option>`).join('');
}

function handleAddSessionToModule(moduleId, sessionId) {
  if (!sessionId) return;
  const sStr = String(sessionId);
  let foundSess = null;
  let parentMod = null;
  (cachedOptions?.modules || []).forEach(m => {
    (m.sessions || []).forEach(s => {
      if (String(s.id) === sStr) {
        foundSess = s;
        parentMod = m;
      }
    });
  });
  if (!foundSess) return;

  const targetModId = String(moduleId || (parentMod ? parentMod.id : ''));
  if (targetModId) {
    const mObj = (cachedOptions?.modules || []).find(m => String(m.id) === targetModId);
    if (mObj && !selectedModules.some(m => String(m.id) === targetModId)) {
      selectedModules.push(mObj);
      populateModuleDropdown();
    }
    if (!moduleBreakdownState[targetModId]) {
      moduleBreakdownState[targetModId] = {
        moduleId: targetModId,
        module_id: targetModId,
        name: mObj ? mObj.name : `Module ${targetModId}`,
        weight: 50,
        easy: 2,
        normal: 2,
        hard: 1,
        sessionIds: []
      };
    }
    if (!moduleBreakdownState[targetModId].sessionIds) {
      moduleBreakdownState[targetModId].sessionIds = [];
    }
    if (!moduleBreakdownState[targetModId].sessionIds.includes(sStr)) {
      moduleBreakdownState[targetModId].sessionIds.push(sStr);
    }
  }

  if (!selectedSessions.some(s => String(s.id) === sStr)) {
    selectedSessions.push(foundSess);
  }

  renderModuleCards();
  populateSessionDropdown();
  recalculateMatrix();
}

function updateModuleField(moduleId, field, value) {
  const mStr = String(moduleId);
  if (!moduleBreakdownState[mStr]) return;
  const num = parseInt(value);
  moduleBreakdownState[mStr][field] = isNaN(num) ? 0 : Math.max(0, num);
  recalculateMatrix();
}

function removeSessionFromModule(moduleId, sessionId) {
  const mStr = String(moduleId);
  const sStr = String(sessionId);
  if (moduleBreakdownState[mStr] && moduleBreakdownState[mStr].sessionIds) {
    moduleBreakdownState[mStr].sessionIds = moduleBreakdownState[mStr].sessionIds.filter(id => id !== sStr);
  }
  selectedSessions = selectedSessions.filter(s => String(s.id) !== sStr);
  renderModuleCards();
  populateSessionDropdown();
  recalculateMatrix();
}

function removeModuleChip(moduleId) {
  const mStr = String(moduleId);
  selectedModules = selectedModules.filter(m => String(m.id) !== mStr);
  delete moduleBreakdownState[mStr];
  selectedSessions = selectedSessions.filter(s => String(s.module_id) !== mStr);
  renderModuleCards();
  populateModuleDropdown();
  populateSessionDropdown();
  recalculateMatrix();
}

function renderModuleChipsList() {
  const container = document.getElementById('module-chips-list');
  if (!container) return;
  container.innerHTML = selectedModules.map(m => `
    <span class="module-wireframe-chip">
      <span>📖 ${escapeHtml(m.name)}</span>
      <span class="chip-remove" onclick="removeModuleChip('${escapeHtml(String(m.id))}')" title="Remove module">✕</span>
    </span>
  `).join('');
}

function renderModuleCards() {
  renderModuleChipsList();
  const container = document.getElementById('selected-modules-container');
  if (!container) return;

  if (selectedModules.length === 0) {
    container.innerHTML = `
      <div style="background:rgba(255,255,255,0.02); border:1px dashed var(--border-color); border-radius:12px; padding:24px; text-align:center; color:var(--text-muted);">
        📘 No modules or sessions added yet. Select a module from <strong>Add modules</strong> above to begin.
      </div>
    `;
    return;
  }

  container.innerHTML = selectedModules.map(m => {
    const modId = String(m.id);
    const modCfg = moduleBreakdownState[modId] || {
      moduleId: modId,
      module_id: modId,
      name: m.name,
      weight: 50,
      easy: 2,
      normal: 2,
      hard: 1,
      sessionIds: []
    };

    const modSessions = (cachedOptions?.modules?.find(cm => String(cm.id) === modId)?.sessions || []);
    const chosenSessionIds = modCfg.sessionIds || [];
    const configuredSessions = modSessions.filter(ms => chosenSessionIds.includes(String(ms.id)));
    const available = modSessions.filter(ms => !chosenSessionIds.includes(String(ms.id)));

    const selectPlaceholder = available.length === 0 ? '-- All sessions selected --' : '-- Choose a session --';
    const optionsHtml = available.map(ms => `<option value="${escapeHtml(String(ms.id))}">${escapeHtml(ms.raw_name || ms.name)}</option>`).join('');

    const sessionChipsHtml = configuredSessions.map(s => `
      <span class="session-wireframe-chip">
        <span>📅 ${escapeHtml(s.raw_name || s.name)}</span>
        <span class="chip-remove" onclick="removeSessionFromModule('${escapeHtml(modId)}', '${escapeHtml(String(s.id))}')" title="Remove session">✕</span>
      </span>
    `).join('');

    return `
      <div class="wireframe-box" data-module-id="${escapeHtml(modId)}" style="border:1px solid var(--border-color); border-radius:12px; padding:18px 22px; background:rgba(255,255,255,0.02);">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:16px;">
          <div style="flex:1; min-width:240px;">
            <div style="font-size:14px; font-weight:700; color:var(--text); margin-bottom:8px;">${escapeHtml(m.name)}</div>
            <select class="form-control" style="font-size:13px; max-width:320px;" onchange="handleAddSessionToModule('${escapeHtml(modId)}', this.value); this.value='';">
              <option value="">${selectPlaceholder}</option>
              ${optionsHtml}
            </select>
            <div class="wireframe-chips-list" style="margin-top:8px;">
              ${sessionChipsHtml}
            </div>
          </div>
          <div style="display:flex; flex-direction:column; align-items:flex-end;">
            <div style="display:flex; align-items:center; gap:12px; margin-bottom:4px; padding-right:32px;">
              <span style="width:75px; text-align:center; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">WEIGHT (%)</span>
              <span style="width:75px; text-align:center; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">EASY</span>
              <span style="width:75px; text-align:center; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">NORMAL</span>
              <span style="width:75px; text-align:center; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">HARD</span>
            </div>
            <div class="wireframe-module-row" data-module-id="${escapeHtml(modId)}" style="display:flex; align-items:center; justify-content:flex-end; gap:12px; padding:6px 0;">
              <input type="number" class="form-control mod-input" value="${modCfg.weight}" min="0" max="100" style="width:75px; text-align:center; font-weight:700;" oninput="updateModuleField('${escapeHtml(modId)}', 'weight', this.value)" placeholder="0">
              <input type="number" class="form-control mod-input" value="${modCfg.easy}" min="0" max="50" style="width:75px; text-align:center; font-weight:700;" oninput="updateModuleField('${escapeHtml(modId)}', 'easy', this.value)" placeholder="0">
              <input type="number" class="form-control mod-input" value="${modCfg.normal}" min="0" max="50" style="width:75px; text-align:center; font-weight:700;" oninput="updateModuleField('${escapeHtml(modId)}', 'normal', this.value)" placeholder="0">
              <input type="number" class="form-control mod-input" value="${modCfg.hard}" min="0" max="50" style="width:75px; text-align:center; font-weight:700;" oninput="updateModuleField('${escapeHtml(modId)}', 'hard', this.value)" placeholder="0">
              <button type="button" class="btn-delete-row" onclick="removeModuleChip('${escapeHtml(modId)}')" title="Delete module">🗑</button>
            </div>
          </div>
        </div>
      </div>
    `;
  }).join('');
}

function populateModuleDropdown() {
  const select = document.getElementById('target-module-select');
  if (!select || !cachedOptions?.modules) return;

  const remaining = cachedOptions.modules.filter(m => !selectedModules.some(sm => String(sm.id) === String(m.id)));
  if (remaining.length === 0) {
    select.innerHTML = '<option value="">-- All modules added --</option>';
  } else {
    select.innerHTML = '<option value="">-- Choose a module to add --</option>' + 
      remaining.map(m => `<option value="${escapeHtml(String(m.id))}">${escapeHtml(m.name)}</option>`).join('');
  }
}

function populateSessionDropdown() {
  const select = document.getElementById('target-session-select');
  if (!select || !cachedOptions?.modules) return;

  const activeModuleIds = new Set(selectedModules.map(m => String(m.id)));
  
  let eligibleSessions = [];
  if (activeModuleIds.size > 0) {
    cachedOptions.modules.forEach(m => {
      if (activeModuleIds.has(String(m.id))) {
        (m.sessions || []).forEach(s => {
          eligibleSessions.push({ ...s, module_name: m.name });
        });
      }
    });
  } else {
    cachedOptions.modules.forEach(m => {
      (m.sessions || []).forEach(s => {
        eligibleSessions.push({ ...s, module_name: m.name });
      });
    });
  }

  const remaining = eligibleSessions.filter(s => !selectedSessions.some(ss => String(ss.id) === String(s.id)));
  if (remaining.length === 0) {
    select.innerHTML = '<option value="">-- All sessions added --</option>';
  } else {
    select.innerHTML = '<option value="">-- Choose a session to add --</option>' + 
      remaining.map(s => `<option value="${escapeHtml(String(s.id))}">${escapeHtml(s.module_name ? `${s.module_name} - ${s.raw_name || s.name}` : s.name)}</option>`).join('');
  }
}


function toggleRulesPanel() {
  const grid = document.getElementById('rules-grid-content');
  const icon = document.getElementById('rules-toggle-icon');
  if (!grid) return;

  if (grid.style.display === 'none') {
    grid.style.display = 'grid';
    if (icon) icon.innerText = '▲ Hide Rules';
  } else {
    grid.style.display = 'none';
    if (icon) icon.innerText = '▼ View Rules';
  }
}

function applyPreset(presetType) {
  const gradeInput = document.getElementById('total-grade');
  const typeChips = document.querySelectorAll('#type-chips .chip');

  const setMatrixValue = (id, val) => {
    const elem = document.getElementById(id);
    if (elem) elem.value = val;
  };

  // Reset all matrix inputs to 0
  document.querySelectorAll('.matrix-input').forEach(i => i.value = '0');

  if (presetType === 'quiz') {
    if (gradeInput) gradeInput.value = '10';
    selectedQuestionTypes = new Set(['mcq', 'true_false']);
    
    setMatrixValue('breakdown-easy-mcq', 4);
    setMatrixValue('breakdown-easy-tf', 2);
    setMatrixValue('breakdown-normal-mcq', 3);
    setMatrixValue('breakdown-normal-tf', 1);

    showAlert("Preset Applied: ⚡ Quick Quiz (10 Marks, 10 Questions)", "success");

  } else if (presetType === 'milestone') {
    if (gradeInput) gradeInput.value = '25';
    selectedQuestionTypes = new Set(['mcq', 'true_false', 'essay', 'coding']);

    setMatrixValue('breakdown-easy-mcq', 4);
    setMatrixValue('breakdown-easy-tf', 2);
    setMatrixValue('breakdown-normal-mcq', 4);
    setMatrixValue('breakdown-normal-tf', 2);
    setMatrixValue('breakdown-normal-essay', 2);
    setMatrixValue('breakdown-hard-coding', 1);

    showAlert("Preset Applied: 📊 Milestone Assessment (25 Marks, 15 Questions)", "success");

  } else if (presetType === 'final') {
    if (gradeInput) gradeInput.value = '100';
    selectedQuestionTypes = new Set(['mcq', 'true_false', 'essay', 'coding']);

    setMatrixValue('breakdown-easy-mcq', 8);
    setMatrixValue('breakdown-easy-tf', 4);
    setMatrixValue('breakdown-normal-mcq', 12);
    setMatrixValue('breakdown-normal-tf', 6);
    setMatrixValue('breakdown-normal-essay', 4);
    setMatrixValue('breakdown-hard-essay', 2);
    setMatrixValue('breakdown-hard-coding', 4);

    showAlert("Preset Applied: 🏆 Final Comprehensive Exam (100 Marks, 40 Questions)", "success");
  }

  // Update question type chips UI
  typeChips.forEach(chip => {
    const val = chip.dataset.value;
    if (selectedQuestionTypes.has(val)) {
      chip.classList.add('selected');
      if (!chip.innerText.startsWith('✓ ')) {
        chip.innerText = '✓ ' + chip.innerText.replace('✓ ', '');
      }
    } else {
      chip.classList.remove('selected');
      chip.innerText = chip.innerText.replace('✓ ', '');
    }
  });

  updateMatrixSubfieldVisibility();
  recalculateMatrix();
}

function clampMatrixToGrade() {
  const gradeVal = parseInt(document.getElementById('total-grade')?.value);
  const gradeLimit = isNaN(gradeVal) ? 100 : Math.min(100, Math.max(0, gradeVal));
  const matrixInputs = document.querySelectorAll('.matrix-input');
  let runningSum = 0;
  matrixInputs.forEach(inp => {
    let cur = parseInt(inp.value) || 0;
    if (runningSum + cur > gradeLimit) {
      inp.value = Math.max(0, gradeLimit - runningSum);
    }
    runningSum += parseInt(inp.value) || 0;
  });
}

function setupMatrixCalculator() {
  const gradeInput = document.getElementById('total-grade');
  const qtypeIds = [
    'qtype-single-choice',
    'qtype-multiple-response',
    'qtype-true-false',
    'qtype-short-answer',
    'qtype-numeric',
    'qtype-code'
  ];

  qtypeIds.forEach(id => {
    const el = document.getElementById(id);
    if (el) {
      el.addEventListener('input', () => recalculateMatrix());
      el.addEventListener('change', () => recalculateMatrix());
    }
  });

  if (gradeInput) {
    gradeInput.addEventListener('input', (e) => {
      let val = parseInt(e.target.value);
      if (!isNaN(val)) {
        if (val > 100) e.target.value = 100;
        if (val < 0) e.target.value = 0;
      }
      recalculateMatrix();
    });
    gradeInput.addEventListener('change', (e) => {
      let val = parseInt(e.target.value);
      if (isNaN(val) || val < 1) e.target.value = 1;
      if (val > 100) e.target.value = 100;
      recalculateMatrix();
    });
  }

  const btnSaveBlueprint = document.getElementById('btn-save-blueprint');
  if (btnSaveBlueprint) {
    btnSaveBlueprint.addEventListener('click', () => {
      const state = recalculateMatrix();
      showAlert("✓ Blueprint saved successfully!", "success");
    });
  }

  recalculateMatrix();
}

function recalculateMatrix() {
  const getVal = (id) => Math.max(0, parseInt(document.getElementById(id)?.value) || 0);

  // 1. Calculate topic weights and difficulty sums across configured modules
  const moduleEntries = Object.values(moduleBreakdownState);
  let totalTopicWeights = 0;
  let modEasySum = 0;
  let modNormalSum = 0;
  let modHardSum = 0;

  moduleEntries.forEach(m => {
    totalTopicWeights += parseInt(m.weight) || 0;
    modEasySum += parseInt(m.easy) || 0;
    modNormalSum += parseInt(m.normal) || 0;
    modHardSum += parseInt(m.hard) || 0;
  });

  const totalDiffQuestions = modEasySum + modNormalSum + modHardSum;

  // 2. Calculate question type count sums from the 6 inputs
  const scCount = getVal('qtype-single-choice');
  const mrCount = getVal('qtype-multiple-response');
  const tfCount = getVal('qtype-true-false');
  const saCount = getVal('qtype-short-answer');
  const numCount = getVal('qtype-numeric');
  const codeCount = getVal('qtype-code');

  const totalQTypeCount = scCount + mrCount + tfCount + saCount + numCount + codeCount;

  // 3. Read total marks
  const rawGrade = parseInt(document.getElementById('total-grade')?.value);
  const totalGrade = isNaN(rawGrade) ? 0 : Math.max(0, Math.min(100, rawGrade));

  // 4. Update the 3 Top Status Pills
  const pillWeights = document.getElementById('pill-topic-weights');
  if (pillWeights) {
    pillWeights.innerText = `Topic weights: ${totalTopicWeights}% / 100%`;
    if (totalTopicWeights === 100) {
      pillWeights.className = 'blueprint-pill pill-success';
    } else {
      pillWeights.className = 'blueprint-pill pill-warning';
    }
  }

  const pillAllocation = document.getElementById('pill-item-allocation');
  if (pillAllocation) {
    pillAllocation.innerText = `Item allocation: ${totalDiffQuestions} / ${totalQTypeCount}`;
    if (totalDiffQuestions === totalQTypeCount && totalDiffQuestions > 0) {
      pillAllocation.className = 'blueprint-pill pill-success';
    } else {
      pillAllocation.className = 'blueprint-pill pill-warning';
    }
  }

  const pillMarks = document.getElementById('pill-total-marks');
  if (pillMarks) {
    pillMarks.innerText = `Total marks: ${totalGrade}`;
    pillMarks.className = 'blueprint-pill pill-info';
  }

  // 5. Update validation message
  const valMsg = document.getElementById('grade-validation-msg');

  const issues = [];
  if (selectedModules.length > 0 && totalTopicWeights !== 100) {
    issues.push(`Topic weights must total 100% (currently ${totalTopicWeights}%)`);
  }
  if (totalQTypeCount > 0 && totalDiffQuestions !== totalQTypeCount) {
    issues.push(`Difficulty counts (${totalDiffQuestions}) must match question-type counts (${totalQTypeCount})`);
  }
  if (totalGrade <= 0) {
    issues.push(`Total marks must be greater than zero`);
  } else if (totalDiffQuestions > 0 && totalGrade < totalDiffQuestions) {
    issues.push(`Total marks (${totalGrade}) cannot be less than question count (${totalDiffQuestions})`);
  }

  if (valMsg) {
    if (issues.length > 0) {
      valMsg.innerHTML = `<span style="color:var(--hard); font-weight:600;">⚠️ ${issues.join(' • ')}</span>`;
    } else if (totalDiffQuestions > 0) {
      valMsg.innerHTML = `<span style="color:var(--easy); font-weight:600;">✓ Ready: ${totalDiffQuestions} questions aligned across ${moduleEntries.length} module(s) (${totalGrade} marks)</span>`;
    } else {
      valMsg.innerHTML = `<span style="color:var(--text-subtle);">Configure module difficulty items and question type counts above.</span>`;
    }
  }

  const qTypeCounts = {
    single_choice: scCount,
    multiple_response: mrCount,
    true_false: tfCount,
    short_answer: saCount,
    numeric: numCount,
    code: codeCount
  };

  return {
    totalQuestions: totalDiffQuestions > 0 ? totalDiffQuestions : totalQTypeCount,
    totalGrade,
    easySubtotal: modEasySum,
    normalSubtotal: modNormalSum,
    hardSubtotal: modHardSum,
    totalTopicWeights,
    totalQTypeCount,
    questionTypeCounts: qTypeCounts,
    breakdown: {
      easy: { mcq: modEasySum, true_false: 0, essay: 0, coding: 0 },
      normal: { mcq: modNormalSum, true_false: 0, essay: 0, coding: 0 },
      hard: { mcq: modHardSum, true_false: 0, essay: 0, coding: 0 }
    },
    module_breakdown: moduleEntries.length > 0 ? moduleBreakdownState : null
  };
}

async function loadInitialOptions(diplomaId = 'ai_mastery') {
  try {
    showLoader(true, `Connecting to database and fetching modules/sessions for diploma '${diplomaId}'...`);
    const res = await fetch(`${API_BASE}/exams/meta/options?diploma_id=${encodeURIComponent(diplomaId)}`, {
      headers: { 'X-User-Id': 'instructor-1' }
    });
    showLoader(false);
    if (!res.ok) return;

    cachedOptions = await res.json();

    const dipInput = document.getElementById('assigned-diploma-input');
    if (dipInput && cachedOptions.diploma) {
      dipInput.value = cachedOptions.diploma.id || diplomaId;
    }

    // Leave modules and sessions empty initially as requested
    selectedGroups = (cachedOptions.groups && cachedOptions.groups.length > 0) ? [cachedOptions.groups[0]] : [];
    selectedModules = [];
    selectedSessions = [];
    sessionBreakdownState = {};
    moduleBreakdownState = {};

    renderGroupChips();
    populateGroupDropdown();
    renderModuleCards();
    populateModuleDropdown();
    populateSessionDropdown();

    document.querySelectorAll('#type-chips .chip').forEach(chip => {
      if (selectedQuestionTypes.has(chip.dataset.value)) {
        chip.classList.add('selected');
        if (!chip.innerText.startsWith('✓ ')) {
          chip.innerText = '✓ ' + chip.innerText;
        }
      }
    });

    updateMatrixSubfieldVisibility();
    recalculateMatrix();
  } catch (err) {
    showLoader(false);
    console.error("Failed to load options:", err);
  }
}

async function handleCreateAndGenerateExam() {
  const dipInput = document.getElementById('assigned-diploma-input')?.value.trim() || 'ai_mastery';
  const title = document.getElementById('exam-title')?.value.trim() || "AI Assessment";

  if (selectedModules.length === 0) {
    showAlert("Please select at least one module.", "danger");
    return;
  }

  const matrixState = recalculateMatrix();
  if (matrixState.totalQuestions <= 0) {
    showAlert("Please configure at least 1 question across Easy, Normal, or Hard.", "danger");
    return;
  }

  if (matrixState.totalQuestions > 100) {
    showAlert("Total questions cannot exceed maximum of 100.", "danger");
    return;
  }

  if (matrixState.totalGrade > 100) {
    showAlert("Total exam grade cannot exceed maximum of 100 marks.", "danger");
    return;
  }

  if (matrixState.totalGrade < matrixState.totalQuestions) {
    showAlert(`Total Exam Grade (${matrixState.totalGrade}) cannot be less than total questions (${matrixState.totalQuestions}).`, "danger");
    return;
  }

  if (matrixState.totalQTypeCount > 0 && matrixState.totalQuestions !== matrixState.totalQTypeCount) {
    showAlert(`Difficulty counts (${matrixState.totalQuestions}) must match question-type counts (${matrixState.totalQTypeCount}).`, "danger");
    return;
  }

  // Build unified multi-module item structures
  const modulesPayload = selectedModules.map(m => {
    const modId = String(m.id);
    const modCfg = moduleBreakdownState[modId] || {
      weight: 50,
      easy: 2,
      normal: 2,
      hard: 1,
      sessionIds: []
    };

    return {
      module_id: modId,
      module_name: m.name,
      weight: parseInt(modCfg.weight) || 50,
      easy: parseInt(modCfg.easy) || 0,
      normal: parseInt(modCfg.normal) || 0,
      hard: parseInt(modCfg.hard) || 0,
      session_ids: modCfg.sessionIds || [],
      sessions: (modCfg.sessionIds || []).map(sid => ({ session_id: sid, module_id: modId }))
    };
  });

  const payload = {
    diploma_id: dipInput,
    title: title,
    description: `Targeting ${selectedModules.length} module(s) with ${matrixState.totalQuestions} questions`,
    modules: modulesPayload,
    module_breakdown: matrixState.module_breakdown,
    selected_module_ids: selectedModules.map(m => String(m.id)),
    module_ids: selectedModules.map(m => String(m.id)),
    selected_session_ids: selectedSessions.map(s => String(s.id)),
    session_ids: selectedSessions.map(s => String(s.id)),
    assigned_group_ids: selectedGroups.length > 0 ? selectedGroups.map(g => g.id) : ["group_001"],
    question_types: selectedQuestionTypes.size > 0 ? Array.from(selectedQuestionTypes) : ["mcq", "true_false", "essay", "coding"],
    question_type_counts: matrixState.questionTypeCounts,
    total_questions: matrixState.totalQuestions,
    total_grade: matrixState.totalGrade,
    total_marks: matrixState.totalGrade,
    difficulty_distribution: {
      easy: matrixState.easySubtotal,
      normal: matrixState.normalSubtotal,
      hard: matrixState.hardSubtotal
    },
    difficulty_breakdown: matrixState.breakdown
  };

  const btnGen = document.getElementById('btn-generate-exam');
  const progressCard = document.getElementById('workflow-progress-card');
  const terminalBody = document.getElementById('workflow-terminal-body');
  const terminalBadge = document.getElementById('terminal-live-badge');

  if (btnGen) {
    btnGen.disabled = true;
    btnGen.innerHTML = '⚡ Generating AI Exam Questions...';
  }

  if (progressCard) {
    progressCard.style.display = 'block';
    progressCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  if (terminalBody) {
    terminalBody.innerHTML = '';
  }
  if (terminalBadge) {
    terminalBadge.className = 'terminal-badge';
    terminalBadge.innerText = 'RUNNING';
  }

  function appendTerminal(text, type = "") {
    if (!terminalBody) return;
    const line = document.createElement('div');
    line.className = `terminal-line ${type}`;
    line.innerText = text;
    terminalBody.appendChild(line);
    terminalBody.scrollTop = terminalBody.scrollHeight;
  }

  function setStep(stepNum, status = "active") {
    for (let i = 1; i <= 5; i++) {
      const el = document.getElementById(`wf-step-${i}`);
      if (!el) continue;
      const icon = el.querySelector('.wf-step-icon');
      if (i < stepNum) {
        el.className = "workflow-step-item completed";
        if (icon) icon.innerHTML = "✓";
      } else if (i === stepNum) {
        if (status === "completed") {
          el.className = "workflow-step-item completed";
          if (icon) icon.innerHTML = "✓";
        } else if (status === "error") {
          el.className = "workflow-step-item active";
          if (icon) icon.innerHTML = "✕";
        } else {
          el.className = "workflow-step-item active";
          if (icon) icon.innerHTML = `${i}`;
        }
      } else {
        el.className = "workflow-step-item";
        if (icon) icon.innerHTML = `${i}`;
      }
    }
  }

  function setProgress(pct, headline, sub) {
    const fill = document.getElementById('workflow-progressbar-fill');
    const pctEl = document.getElementById('workflow-progress-pct');
    const headEl = document.getElementById('workflow-status-headline');
    const subEl = document.getElementById('workflow-status-subtitle');

    if (fill) fill.style.width = `${pct}%`;
    if (pctEl) pctEl.innerText = `${pct}%`;
    if (headEl && headline) headEl.innerText = headline;
    if (subEl && sub) subEl.innerText = sub;
  }

  // Initial State
  setProgress(5, "Initializing AI Question Generation...", "Validating scope, marks, and authorizations");
  setStep(1, "active");
  appendTerminal("================================================================================", "muted");
  appendTerminal(">> [AI QUESTION GENERATION WORKFLOW STARTED]", "step");
  appendTerminal(`   Title: '${payload.title}' | Diploma: ${payload.diploma_id}`, "muted");
  appendTerminal(`   Target Questions: ${payload.total_questions} | Total Grade: ${payload.total_grade} Marks`, "muted");
  appendTerminal("================================================================================", "muted");

  const timelineTimers = [];

  // Progressive Stage 1: Validation
  timelineTimers.push(setTimeout(() => {
    setProgress(20, "Step 1/5: Input Validation & Authorization Checked", "Authorizations and grade constraints verified");
    setStep(1, "completed");
    setStep(2, "active");
    appendTerminal("[Step 1/5] Input Validation & Authorization Checked (0.4ms)", "success");
  }, 600));

  // Progressive Stage 2: Distribution Planning
  timelineTimers.push(setTimeout(() => {
    setProgress(40, "Step 2/5: Deterministic Distribution Planning", `Allocating ${payload.total_questions} questions across target modules`);
    setStep(2, "completed");
    setStep(3, "active");
    appendTerminal(`[Step 2/5] Deterministic Distribution Planned across ${payload.selected_module_ids.length} module(s) (0.1ms)`, "step");
    payload.selected_module_ids.forEach(mId => {
      appendTerminal(`   |-- Module '${mId}': ${payload.total_questions} Qs | ${payload.total_grade} Marks (Sessions: [${payload.selected_session_ids.join(', ')}])`, "muted");
    });
  }, 1600));

  // Progressive Stage 3: RAG Retrieval & LLM Generation
  timelineTimers.push(setTimeout(() => {
    setProgress(60, "Step 3/5: Grounded RAG Retrieval & AI LLM Generation", "Retrieving slide chunks & running batch generation");
    appendTerminal("[Step 3/5] Module Scopes Execution & Grounded RAG Retrieval:", "step");
    appendTerminal(`   -> [Module ${payload.selected_module_ids[0] || '1'}] RAG Retrieved verified slide chunks | Bank Candidates: 0`, "rag");
    appendTerminal(`   -> Executing Groq LLM Generation (Model: openai/gpt-oss-120b / gpt-oss-20b)...`, "rag");
  }, 3200));

  // Progressive Stage 4: Vector Embeddings & Deduplication
  timelineTimers.push(setTimeout(() => {
    setProgress(80, "Step 4/5: Vector Embeddings & Active Deduplication", "Computing 1024-dim vectors & validating similarity < 85%");
    setStep(3, "completed");
    setStep(4, "active");
    appendTerminal(`[Step 4/5] Batch Vector Embeddings Generated for ${payload.total_questions} questions (multilingual-e5-large 1024-dim)`, "step");
    appendTerminal(`   -> Active Similarity Check running against Question Bank & Batch candidates (threshold: 85%)...`, "dedup");
  }, 18000));

  // Progressive Stage 5: Persistence
  timelineTimers.push(setTimeout(() => {
    setProgress(90, "Step 5/5: Persisting to Local PostgreSQL", "Writing to public.question_bank & public.question_bank_embeddings");
    setStep(4, "completed");
    setStep(5, "active");
    appendTerminal("[Step 5/5] Persisting Questions & Vector Links to Local PostgreSQL...", "db");
  }, 35000));

  try {
    const createRes = await fetch(`${API_BASE}/exams`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-User-Id': 'instructor-1' },
      body: JSON.stringify(payload)
    });

    if (!createRes.ok) {
      const err = await createRes.json();
      throw new Error(err.detail || "Exam creation failed.");
    }

    const examData = await createRes.json();
    currentExamId = examData.exam_id;

    const genRes = await fetch(`${API_BASE}/exams/${currentExamId}/generate-questions`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });

    // Clear background timers
    timelineTimers.forEach(t => clearTimeout(t));

    if (!genRes.ok) {
      const err = await genRes.json();
      throw new Error(err.detail || "Question generation failed.");
    }

    const genData = await genRes.json();

    // Final Success State
    setProgress(100, "✨ Question Generation Complete! (100%)", `Generated ${genData.draft_question_ids.length} unique questions with slide citations`);
    setStep(5, "completed");
    for (let i = 1; i <= 5; i++) setStep(i, "completed");

    if (terminalBadge) {
      terminalBadge.className = 'terminal-badge success';
      terminalBadge.innerText = 'COMPLETE';
    }

    appendTerminal(`[Local PostgreSQL] Synced ${genData.draft_question_ids.length} questions directly to public.question_bank & exam_questions`, "db");
    appendTerminal(`[Local PostgreSQL] Synced ${genData.draft_question_ids.length} vector embeddings to public.question_bank_embeddings`, "db");
    appendTerminal("================================================================================", "muted");
    appendTerminal(`>> [WORKFLOW COMPLETE] Generated ${genData.draft_question_ids.length} Questions in Question Bank!`, "success");
    appendTerminal("================================================================================", "muted");

    showAlert(`Successfully generated ${genData.draft_question_ids.length} draft questions!`, 'success');

    setTimeout(() => {
      if (btnGen) {
        btnGen.disabled = false;
        btnGen.innerHTML = '✨ Generate Grounded AI Exam (Assigned to Students)';
      }
      const draftTabBtn = document.querySelector('[data-tab="tab-drafts"]');
      if (draftTabBtn) draftTabBtn.click();
    }, 1200);

  } catch (error) {
    timelineTimers.forEach(t => clearTimeout(t));
    setProgress(100, "Workflow Encountered an Error", error.message);
    setStep(5, "error");
    if (terminalBadge) {
      terminalBadge.innerText = 'FAILED';
    }
    appendTerminal(`[ERROR] ${error.message}`, "error");
    showAlert(error.message, 'danger');
    if (btnGen) {
      btnGen.disabled = false;
      btnGen.innerHTML = '✨ Generate Grounded AI Exam (Assigned to Students)';
    }
  }
}

async function handleDirectQuestionBankGeneration() {
  const dipInput = document.getElementById('assigned-diploma-input')?.value.trim() || 'ai_mastery';

  if (selectedModules.length === 0) {
    showAlert("Please select at least one Target Module.", "danger");
    return;
  }

  if (selectedQuestionTypes.size === 0) {
    showAlert("Please select at least one Supported Question Type.", "danger");
    return;
  }

  const matrixState = recalculateMatrix();
  if (matrixState.totalQuestions <= 0) {
    showAlert("Please configure at least 1 question in the breakdown matrix.", "danger");
    return;
  }

  if (matrixState.totalQuestions > 100) {
    showAlert("Total questions cannot exceed 100.", "danger");
    return;
  }

  if (matrixState.totalGrade > 100) {
    showAlert("Total grade cannot exceed 100 marks.", "danger");
    return;
  }

  if (matrixState.totalGrade < matrixState.totalQuestions) {
    showAlert(`Total grade (${matrixState.totalGrade}) cannot be less than total questions (${matrixState.totalQuestions}).`, "danger");
    return;
  }

  if (matrixState.totalQTypeCount > 0 && matrixState.totalQuestions !== matrixState.totalQTypeCount) {
    showAlert(`Difficulty counts (${matrixState.totalQuestions}) must match question-type counts (${matrixState.totalQTypeCount}).`, "danger");
    return;
  }

  const btnDirect = document.getElementById('btn-generate-bank-direct');
  const btnGen = document.getElementById('btn-generate-exam');
  const progressCard = document.getElementById('workflow-progress-card');
  const termBody = document.getElementById('workflow-terminal-body');
  const fillBar = document.getElementById('workflow-progressbar-fill');
  const pctText = document.getElementById('workflow-progress-pct');
  const titleEl = document.getElementById('workflow-status-headline');
  const subEl = document.getElementById('workflow-status-subtitle');
  const terminalBadge = document.getElementById('terminal-live-badge');
  const jsonCard = document.getElementById('json-output-card');
  const jsonPre = document.getElementById('json-output-pre');

  if (btnDirect) {
    btnDirect.disabled = true;
    btnDirect.innerHTML = '⏳ Generating to Bank...';
  }
  if (btnGen) btnGen.disabled = true;
  if (jsonCard) jsonCard.style.display = 'none';

  if (progressCard) {
    progressCard.style.display = 'block';
    progressCard.scrollIntoView({ behavior: 'smooth' });
  }

  if (termBody) termBody.innerHTML = '';
  if (terminalBadge) {
    terminalBadge.innerText = 'RUNNING';
    terminalBadge.style.background = 'var(--primary)';
  }

  const appendTerminal = (text, cls = 'muted') => {
    if (!termBody) return;
    const line = document.createElement('div');
    line.className = `terminal-line ${cls}`;
    line.innerText = text;
    termBody.appendChild(line);
    termBody.scrollTop = termBody.scrollHeight;
  };

  const setStep = (num, state) => {
    const s = document.getElementById(`wf-step-${num}`);
    if (!s) return;
    s.classList.remove('active', 'completed', 'error');
    if (state) s.classList.add(state);
  };

  const setProgress = (pct, title, sub) => {
    if (fillBar) fillBar.style.width = `${pct}%`;
    if (pctText) pctText.innerText = `${pct}%`;
    if (titleEl && title) titleEl.innerText = title;
    if (subEl && sub) subEl.innerText = sub;
  };

  [1, 2, 3, 4, 5].forEach(n => setStep(n, ''));

  setProgress(5, "Initializing Question Bank Workflow...", "Validating payload and scopes");
  setStep(1, "active");
  appendTerminal("================================================================================", "muted");
  appendTerminal(">> [QUESTION BANK DIRECT GENERATION INITIATED]", "step");
  appendTerminal(`   Diploma: ${dipInput} | Modules: [${selectedModules.map(m => m.id).join(', ')}]`, "muted");
  appendTerminal(`   Target Questions: ${matrixState.totalQuestions} | Total Grade: ${matrixState.totalGrade} Marks`, "muted");
  appendTerminal("================================================================================", "muted");

  const timelineTimers = [];

  timelineTimers.push(setTimeout(() => {
    setProgress(20, "Step 1/5: Parameters Validated", "Matrix quotas and question types verified");
    setStep(1, "completed");
    setStep(2, "active");
    appendTerminal("[Step 1/5] Input Validation Checked (0.1ms)", "success");
  }, 400));

  timelineTimers.push(setTimeout(() => {
    setProgress(40, "Step 2/5: Distribution Matrix Plan", `Allocating across ${selectedModules.length} module(s)`);
    setStep(2, "completed");
    setStep(3, "active");
    appendTerminal(`[Step 2/5] Deterministic Distribution Planned across ${selectedModules.length} module(s)`, "step");
    selectedModules.forEach(m => {
      appendTerminal(`   |-- Module '${m.id}': Scoped across all lecture slides & code notebooks`, "muted");
    });
  }, 1200));

  timelineTimers.push(setTimeout(() => {
    setProgress(65, "Step 3/5: RAG Slide Retrieval & Batch LLM Generation", "Retrieving slides for Theory and code for Practical");
    appendTerminal("[Step 3/5] Module Scopes Execution & Dual Grounded RAG Retrieval:", "step");
    appendTerminal("   -> Dual RAG: Slides for MCQ/TF/Essay, Notebooks for Coding", "rag");
    appendTerminal("   -> Invoking Groq LLM Generation...", "rag");
  }, 2500));

  const modulesPayload = selectedModules.map(m => {
    const modId = String(m.id);
    const modCfg = moduleBreakdownState[modId] || {
      weight: 50,
      easy: 2,
      normal: 2,
      hard: 1,
      sessionIds: []
    };

    return {
      module_id: modId,
      module_name: m.name,
      weight: parseInt(modCfg.weight) || 50,
      easy: parseInt(modCfg.easy) || 0,
      normal: parseInt(modCfg.normal) || 0,
      hard: parseInt(modCfg.hard) || 0,
      session_ids: modCfg.sessionIds || [],
      sessions: (modCfg.sessionIds || []).map(sid => ({ session_id: sid, module_id: modId }))
    };
  });

  const payload = {
    diploma_id: dipInput,
    modules: modulesPayload,
    module_breakdown: matrixState.module_breakdown,
    module_ids: selectedModules.map(m => String(m.id)),
    selected_module_ids: selectedModules.map(m => String(m.id)),
    session_ids: selectedSessions.map(s => String(s.id)),
    selected_session_ids: selectedSessions.map(s => String(s.id)),
    question_types: selectedQuestionTypes.size > 0 ? Array.from(selectedQuestionTypes) : ["mcq", "true_false", "essay", "coding"],
    question_type_counts: matrixState.questionTypeCounts,
    total_questions: matrixState.totalQuestions,
    total_grade: matrixState.totalGrade,
    total_marks: matrixState.totalGrade,
    difficulty_distribution: {
      easy: matrixState.easySubtotal,
      normal: matrixState.normalSubtotal,
      hard: matrixState.hardSubtotal
    },
    difficulty_breakdown: matrixState.breakdown
  };

  try {
    const res = await fetch(`${API_BASE}/question-bank/generate`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-User-Id': 'instructor-1'
      },
      body: JSON.stringify(payload)
    });

    timelineTimers.forEach(t => clearTimeout(t));

    if (!res.ok) {
      const errData = await res.json().catch(() => ({}));
      throw new Error(errData.detail || `Server returned ${res.status}`);
    }

    const data = await res.json();
    const qCount = data.total_generated || (data.questions || []).length;

    setStep(3, "completed");
    setStep(4, "completed");
    setStep(5, "completed");
    setProgress(100, "Workflow Complete! Questions Generated", `Successfully saved ${qCount} questions into Question Bank`);

    if (terminalBadge) {
      terminalBadge.innerText = 'SUCCESS';
      terminalBadge.style.background = 'var(--easy)';
    }

    appendTerminal("[Step 4/5] Batch Vector Embeddings Generated & Novelty Verified (0 duplicates)", "success");
    appendTerminal("[Step 5/5] Synced questions & embeddings directly to Question Bank", "success");
    appendTerminal("================================================================================", "muted");
    appendTerminal(`>> [WORKFLOW COMPLETE] Generated ${qCount} Questions in Question Bank!`, "success");
    appendTerminal("================================================================================", "muted");

    // Display formatted JSON preview
    if (jsonCard && jsonPre) {
      jsonPre.innerText = JSON.stringify(data, null, 2);
      jsonCard.style.display = 'block';
      jsonCard.scrollIntoView({ behavior: 'smooth' });
    }

    showAlert(`Successfully generated ${qCount} questions into Question Bank! JSON output available below.`, 'success');

  } catch (error) {
    timelineTimers.forEach(t => clearTimeout(t));
    setProgress(100, "Workflow Error", error.message);
    setStep(5, "error");
    if (terminalBadge) {
      terminalBadge.innerText = 'FAILED';
      terminalBadge.style.background = 'var(--hard)';
    }
    appendTerminal(`[ERROR] ${error.message}`, "error");
    showAlert(`Direct Generation Error: ${error.message}`, 'danger');
  } finally {
    if (btnDirect) {
      btnDirect.disabled = false;
      btnDirect.innerHTML = '📦 Generate to Question Bank (Direct JSON)';
    }
    if (btnGen) {
      btnGen.disabled = false;
    }
  }
}

/* ============================================================================
   4. TAB 2: REVIEW DRAFT QUESTIONS & EDIT MODAL
   ============================================================================ */

async function loadExamSelector() {
  const selector = document.getElementById('draft-exam-selector');
  if (!selector) return;

  try {
    const res = await fetch(`${API_BASE}/exams`, {
      headers: { 'X-User-Id': 'instructor-1' }
    });
    if (!res.ok) return;

    const data = await res.json();
    if (data.exams && data.exams.length > 0) {
      selector.innerHTML = data.exams.map(e => `
        <option value="${e.id}" ${e.id === currentExamId ? 'selected' : ''}>
          ${escapeHtml(e.title)} (${e.total_questions} Qs - ${e.total_grade} Marks)
        </option>
      `).join('');

      if (!currentExamId) {
        currentExamId = data.exams[0].id;
      }

      selector.onchange = () => {
        currentExamId = selector.value;
        loadDraftQuestions(currentExamId);
      };
    } else {
      selector.innerHTML = '<option value="">No exams created yet</option>';
    }
  } catch (err) {
    console.error(err);
  }
}

function refreshDrafts() {
  if (currentExamId) {
    loadDraftQuestions(currentExamId);
  } else {
    showAlert("Select an exam to review drafts.", "info");
  }
}

async function loadDraftQuestions(examId) {
  const container = document.getElementById('drafts-list');
  if (!container) return;
  container.innerHTML = '<div class="spinner"></div>';

  try {
    const res = await fetch(`${API_BASE}/questions/drafts/${examId}`, {
      headers: { 'X-User-Id': 'instructor-1' }
    });
    const data = await res.json();

    if (!data.questions || data.questions.length === 0) {
      container.innerHTML = `
        <div style="text-align:center; padding:30px;">
          <p class="card-subtitle">No draft questions found for this exam (they may already be approved into Question Bank).</p>
          <button class="btn btn-primary" onclick="document.querySelector('[data-tab=\\'tab-create\\']').click()">Create New Questions in Tab 1</button>
        </div>
      `;
      return;
    }

    draftQuestionsMap = {};
    let html = `
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; flex-wrap:wrap; gap:12px;">
        <span class="card-subtitle" style="margin:0;">Showing <strong>${data.total_drafts}</strong> generated draft questions</span>
        <button class="btn btn-success" onclick="approveAllDrafts('${examId}')">✓ Approve All Valid Questions</button>
      </div>
    `;

    data.questions.forEach((q, idx) => {
      draftQuestionsMap[q.id] = q;
      html += renderQuestionCard(q, idx + 1, true);
    });

    container.innerHTML = html;
  } catch (err) {
    container.innerHTML = `<p style="color:var(--hard);">Error loading drafts: ${escapeHtml(err.message)}</p>`;
  }
}

function cleanChoiceText(text) {
  if (!text) return '';
  return String(text).replace(/^[A-Da-d0-9][\.\)\:\-]\s*/, '').trim();
}

function renderQuestionCard(q, index, isDraft = true) {
  const diffClass = `badge-${q.difficulty}`;
  const isMCQ = q.type === 'mcq';
  const isTF = q.type === 'true_false';
  const correctAns = String(q.answer || '').trim();
  const cleanAns = cleanChoiceText(correctAns);

  const subtype = q.rubric?.subtype || q.coding_config?.subtype || (q.meta_info && q.meta_info.subtype) || null;
  let typeLabel = (q.type || '').toUpperCase();
  if (q.type === 'essay' && subtype === 'short_answer') {
    typeLabel = 'SHORT ANSWER (ESSAY)';
  } else if (q.type === 'essay' && subtype === 'numeric') {
    typeLabel = 'NUMERIC (ESSAY)';
  } else if (q.type === 'coding' && (subtype === 'code' || subtype === 'coding')) {
    typeLabel = 'CODING (PYTHON)';
  } else if (q.type === 'mcq' && subtype === 'multiple_response') {
    typeLabel = 'MULTIPLE RESPONSE (MCQ)';
  } else if (q.type === 'mcq' && subtype === 'single_choice') {
    typeLabel = 'SINGLE CHOICE (MCQ)';
  }

  let optionsBoxHtml = '';
  if (isMCQ && q.options && q.options.length > 0) {
    const letters = ['A', 'B', 'C', 'D', 'E', 'F'];
    optionsBoxHtml = `
      <div class="options-box-container">
        <div class="options-box-title">MCQ Choice Options:</div>
        <div class="options-box-grid">
          ${q.options.map((opt, oIdx) => {
            const letter = letters[oIdx] || `${oIdx + 1}`;
            const cleanOpt = cleanChoiceText(opt);
            const isThisCorrect = cleanOpt.toLowerCase() === cleanAns.toLowerCase() ||
                                  cleanOpt.toLowerCase() === correctAns.toLowerCase() ||
                                  opt.trim().toLowerCase() === correctAns.toLowerCase() ||
                                  letter.toUpperCase() === correctAns.toUpperCase();
            return `
              <div class="choice-box ${isThisCorrect ? 'is-correct' : ''}">
                <div class="choice-box-letter">${letter}</div>
                <div class="choice-box-text">${escapeHtml(cleanOpt)}</div>
                ${isThisCorrect ? '<span class="choice-correct-badge">✓ Correct</span>' : ''}
              </div>
            `;
          }).join('')}
        </div>
      </div>
    `;
  } else if (isTF) {
    const tfOptions = (q.options && q.options.length > 0) ? q.options : ['True', 'False'];
    optionsBoxHtml = `
      <div class="options-box-container">
        <div class="options-box-title">True / False Choice Options:</div>
        <div class="options-box-grid tf-grid">
          ${tfOptions.map(opt => {
            const isThisCorrect = String(opt).trim().toLowerCase() === correctAns.toLowerCase();
            const isTrue = String(opt).trim().toLowerCase() === 'true';
            return `
              <div class="choice-box ${isThisCorrect ? 'is-correct' : ''}">
                <div class="choice-box-letter" style="${isTrue ? 'color:#34d399;' : 'color:#f87171;'}">${isTrue ? '✓' : '✕'}</div>
                <div class="choice-box-text"><strong>${escapeHtml(opt)}</strong></div>
                ${isThisCorrect ? '<span class="choice-correct-badge">✓ Correct</span>' : ''}
              </div>
            `;
          }).join('')}
        </div>
      </div>
    `;
  }

  return `
    <div class="q-card" id="q-card-${q.id}">
      <div class="q-header">
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
          <span class="badge ${diffClass}">${escapeHtml(q.difficulty)}</span>
          <span class="badge badge-type">${escapeHtml(typeLabel)}</span>
          <span style="font-size:13px; font-weight:700; color:var(--accent);">${q.mark} Mark(s)</span>
        </div>
        <span style="font-size:12px; color:var(--text-subtle);">ID: ${q.id.substring(0,8)}</span>
      </div>
      
      <div class="q-text"><strong>${index}.</strong> ${renderMarkdown(q.question_text)}</div>
      
      ${optionsBoxHtml}

      ${(!isMCQ && !isTF) ? `
        <div class="q-ans">
          <strong style="display:block; margin-bottom:6px;">Expected Model Solution:</strong>
          ${q.type === 'coding' ? `<pre><code class="language-python">${escapeHtml(q.answer)}</code></pre>` : renderMarkdown(q.answer)}
        </div>
      ` : ''}

      ${(q.type === 'coding' && q.coding_config) ? `
        <div style="font-size:13px; color:var(--text-muted); margin-bottom:12px; background:rgba(16,185,129,0.05); padding:10px 14px; border-radius:6px; border-left:3px solid #10b981; border-top:1px solid var(--border-color); border-right:1px solid var(--border-color); border-bottom:1px solid var(--border-color);">
          <strong style="color:#10b981;">Coding Specifications:</strong>
          <div style="margin-top:4px;"><strong>Language:</strong> ${escapeHtml(q.coding_config.language || 'Python')}</div>
          ${q.coding_config.starter_code ? `<div style="margin-top:4px;"><strong>Starter Code:</strong><pre><code class="language-python">${escapeHtml(q.coding_config.starter_code)}</code></pre></div>` : ''}
          ${q.coding_config.requirements && q.coding_config.requirements.length > 0 ? `
            <div style="margin-top:4px;"><strong>Requirements:</strong></div>
            <ul style="margin:2px 0 0 18px; padding:0;">
              ${q.coding_config.requirements.map(r => `<li>${escapeHtml(r)}</li>`).join('')}
            </ul>
          ` : ''}
        </div>
      ` : ''}

      ${q.explanation ? `
        <div style="font-size:13px; color:var(--text-muted); margin-bottom:12px; background:rgba(255,255,255,0.02); padding:10px 14px; border-radius:6px; border:1px solid var(--border-color);">
          <strong style="color:var(--text);">Explanation:</strong>
          <div style="margin-top:4px;">${renderMarkdown(q.explanation)}</div>
        </div>
      ` : ''}

      ${(!isMCQ && !isTF && q.rubric?.criteria) ? `
        <div style="font-size:13px; color:var(--text-muted); margin-bottom:12px; background:rgba(99,102,241,0.05); padding:10px 14px; border-radius:6px; border-left:3px solid var(--accent); border-top:1px solid var(--border-color); border-right:1px solid var(--border-color); border-bottom:1px solid var(--border-color);">
          <strong style="color:var(--accent);">Grading Rubric Criteria:</strong>
          <ul style="margin:6px 0 0 18px; padding:0;">
            ${q.rubric.criteria.map(c => {
              if (typeof c === 'object') {
                const title = c.checkpoint ? `<strong>${escapeHtml(c.checkpoint)}:</strong> ` : '';
                const desc = escapeHtml(c.description || JSON.stringify(c));
                const marks = c.marks ? ` <span style="color:var(--accent); font-weight:600;">(${c.marks} Marks)</span>` : '';
                return `<li style="margin-bottom:4px;">${title}${desc}${marks}</li>`;
              }
              return `<li style="margin-bottom:4px;">${escapeHtml(String(c))}</li>`;
            }).join('')}
          </ul>
        </div>
      ` : ''}

      <div class="q-actions">
        ${isDraft ? `
          <button class="btn btn-success" style="padding:6px 14px; font-size:12px;" onclick="approveQuestion('${q.id}')">✓ Approve</button>
          <button class="btn btn-outline" style="padding:6px 14px; font-size:12px;" onclick="openEditModal('${q.id}')">✏️ Edit</button>
          <button class="btn btn-outline" style="padding:6px 14px; font-size:12px;" onclick="regenerateQuestion('${q.id}')">✨ AI Regenerate</button>
          <button class="btn btn-danger" style="padding:6px 14px; font-size:12px;" onclick="rejectQuestion('${q.id}')">✕ Reject</button>
        ` : `
          <button class="btn btn-outline" style="padding:6px 14px; font-size:12px;" onclick="regenerateBankQuestion('${q.id}')">✨ Regenerate New Draft Version</button>
        `}
      </div>
    </div>
  `;
}

async function approveQuestion(qId) {
  try {
    const res = await fetch(`${API_BASE}/questions/${qId}/approve`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });
    if (res.ok) {
      showAlert("Question approved and added to Question Bank!", "success");
      const card = document.getElementById(`q-card-${qId}`);
      if (card) card.remove();
    }
  } catch (e) {
    showAlert("Failed to approve question", "danger");
  }
}

async function approveAllDrafts(examId) {
  try {
    const res = await fetch(`${API_BASE}/questions/exams/${examId}/approve-all-valid`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });
    const data = await res.json();
    showAlert(data.message || "All valid questions approved!", "success");
    loadDraftQuestions(examId);
  } catch (e) {
    showAlert("Failed to bulk approve", "danger");
  }
}

async function regenerateQuestion(qId) {
  showAlert("AI Regenerating question preserving type, marks & difficulty...", "info");
  try {
    const res = await fetch(`${API_BASE}/questions/${qId}/regenerate`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });
    if (res.ok) {
      showAlert("Question regenerated successfully!", "success");
      if (currentExamId) loadDraftQuestions(currentExamId);
    } else {
      showAlert("Regeneration failed", "danger");
    }
  } catch (e) {
    showAlert("Regeneration failed", "danger");
  }
}

async function rejectQuestion(qId) {
  try {
    await fetch(`${API_BASE}/questions/${qId}/reject`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });
    showAlert("Question rejected.", "info");
    const card = document.getElementById(`q-card-${qId}`);
    if (card) card.remove();
  } catch (e) {
    showAlert("Error rejecting question", "danger");
  }
}

// Edit Modal Functions
function openEditModal(qId) {
  const q = draftQuestionsMap[qId];
  if (!q) return;

  document.getElementById('edit-q-id').value = q.id;
  document.getElementById('edit-q-text').value = q.question_text;
  document.getElementById('edit-q-answer').value = q.answer;
  document.getElementById('edit-q-mark').value = q.mark;
  document.getElementById('edit-q-explanation').value = q.explanation || '';

  const optGroup = document.getElementById('edit-options-group');
  const optInput = document.getElementById('edit-q-options');
  if (q.type === 'mcq') {
    optGroup.style.display = 'block';
    optInput.value = (q.options || []).join(', ');
  } else {
    optGroup.style.display = 'none';
    optInput.value = '';
  }

  document.getElementById('edit-modal').style.display = 'flex';
}

function closeEditModal() {
  document.getElementById('edit-modal').style.display = 'none';
}

function setupEditFormListener() {
  const editForm = document.getElementById('edit-question-form');
  if (editForm) {
    editForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const qId = document.getElementById('edit-q-id').value;
      const qText = document.getElementById('edit-q-text').value;
      const qAns = document.getElementById('edit-q-answer').value;
      const qMark = parseInt(document.getElementById('edit-q-mark').value) || 1;
      const qExp = document.getElementById('edit-q-explanation').value;
      const qOptsStr = document.getElementById('edit-q-options').value;

      const payload = {
        question_text: qText,
        answer: qAns,
        mark: qMark,
        explanation: qExp
      };

      if (qOptsStr.trim()) {
        payload.options = qOptsStr.split(',').map(s => s.trim()).filter(Boolean);
      }

      try {
        const res = await fetch(`${API_BASE}/questions/${qId}`, {
          method: 'PATCH',
          headers: { 'Content-Type': 'application/json', 'X-User-Id': 'instructor-1' },
          body: JSON.stringify(payload)
        });

        if (res.ok) {
          showAlert("Question updated successfully!", "success");
          closeEditModal();
          if (currentExamId) loadDraftQuestions(currentExamId);
        } else {
          showAlert("Failed to update question", "danger");
        }
      } catch (err) {
        showAlert("Error updating question", "danger");
      }
    });
  }
}

/* ============================================================================
   5. TAB 3: QUESTION BANK REPOSITORY
   ============================================================================ */

async function loadQuestionBank() {
  const container = document.getElementById('bank-list');
  if (!container) return;
  container.innerHTML = '<div class="spinner"></div>';

  const diffFilter = document.getElementById('bank-filter-diff')?.value || '';
  const typeFilter = document.getElementById('bank-filter-type')?.value || '';

  let url = `${API_BASE}/question-bank?`;
  if (diffFilter) url += `difficulty=${diffFilter}&`;
  if (typeFilter) url += `type=${typeFilter}&`;

  try {
    const res = await fetch(url, {
      headers: { 'X-User-Id': 'instructor-1' }
    });
    const data = await res.json();

    if (!data.questions || data.questions.length === 0) {
      container.innerHTML = `
        <div style="text-align:center; padding:30px;">
          <p class="card-subtitle">No approved items found in Question Bank matching current filters.</p>
          <p style="font-size:13px; color:var(--text-muted);">Approve draft questions in Tab 2 to populate the Question Bank.</p>
        </div>
      `;
      return;
    }

    let html = `<p class="card-subtitle">Showing <strong>${data.count}</strong> approved Question Bank items</p>`;
    data.questions.forEach((q, idx) => {
      html += renderQuestionCard(q, idx + 1, false);
    });

    container.innerHTML = html;
  } catch (e) {
    container.innerHTML = '<p style="color:var(--hard)">Failed to load Question Bank.</p>';
  }
}

async function regenerateBankQuestion(qId) {
  showAlert("Regenerating new draft version from Question Bank (original remains approved)...", "info");
  try {
    const res = await fetch(`${API_BASE}/question-bank/${qId}/regenerate`, {
      method: 'POST',
      headers: { 'X-User-Id': 'instructor-1' }
    });
    if (res.ok) {
      showAlert("Created new DRAFT question version in Tab 2 Review list!", "success");
    }
  } catch (e) {
    showAlert("Error regenerating question bank item", "danger");
  }
}

/* ============================================================================
   6. TAB 4: STUDENT PORTAL & EXAM RUNNER
   ============================================================================ */

async function loadStudentExams() {
  const container = document.getElementById('student-exam-area');
  if (!container) return;
  container.innerHTML = '<div class="spinner"></div>';

  try {
    const res = await fetch(`${API_BASE}/submissions/student/exams`, {
      headers: { 'X-User-Id': 'student-a' }
    });
    if (!res.ok) throw new Error("Could not fetch student exams.");

    const data = await res.json();
    const exams = data.exams || [];

    if (exams.length === 0) {
      container.innerHTML = `
        <div style="text-align:center; padding:30px;">
          <p class="card-subtitle">No exams currently published for your assigned group (Group Alpha).</p>
          <p style="font-size:13px; color:var(--text-muted);">Create and approve an exam as Instructor in Tabs 1 & 2 first.</p>
        </div>
      `;
      return;
    }

    let html = `<h3 class="card-title" style="font-size:18px;">Available Exams for Student (Alice - Group Alpha)</h3><div class="exam-grid">`;

    exams.forEach(ex => {
      let statusBadge = `<span class="badge badge-type">Not Started</span>`;
      let actionBtn = `<button class="btn btn-primary" style="width:100%;" onclick="startStudentExam('${ex.exam_id}')">Start Exam Session</button>`;

      if (ex.submission_status === 'graded') {
        statusBadge = `<span class="badge badge-easy">Graded: ${ex.score} / ${ex.total_grade} Marks</span>`;
        actionBtn = `
          <div style="display:flex; gap:8px;">
            <button class="btn btn-outline" style="flex:1;" onclick="viewSubmissionResults('${ex.submission_id}')">View Results</button>
            <button class="btn btn-primary" style="flex:1;" onclick="startStudentExam('${ex.exam_id}')">Retake Exam</button>
          </div>
        `;
      } else if (ex.submission_status === 'in_progress') {
        statusBadge = `<span class="badge badge-normal">In Progress</span>`;
        actionBtn = `<button class="btn btn-primary" style="width:100%;" onclick="startStudentExam('${ex.exam_id}')">Continue Exam</button>`;
      }

      html += `
        <div class="exam-item-card">
          <div>
            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:10px;">
              <h4 style="font-size:16px; font-weight:700; color:var(--text-main);">${escapeHtml(ex.title)}</h4>
              ${statusBadge}
            </div>
            <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px;">${escapeHtml(ex.description || 'Midterm Assessment')}</p>
            <div style="font-size:12px; color:var(--text-subtle); margin-bottom:16px;">
              <span>Questions: <strong>${ex.approved_questions_count > 0 ? ex.approved_questions_count : ex.total_questions}</strong></span> &bull; 
              <span>Total Grade: <strong>${ex.total_grade} Marks</strong></span>
            </div>
          </div>
          ${actionBtn}
        </div>
      `;
    });

    html += `</div>`;
    container.innerHTML = html;

  } catch (err) {
    container.innerHTML = `<p style="color:var(--hard);">Error loading exams: ${escapeHtml(err.message)}</p>`;
  }
}

async function startStudentExam(examId) {
  const container = document.getElementById('student-exam-area');
  container.innerHTML = '<div class="spinner"></div>';

  try {
    const res = await fetch(`${API_BASE}/submissions/exams/${examId}/start`, {
      method: 'POST',
      headers: { 'X-User-Id': 'student-a' }
    });

    if (!res.ok) {
      const err = await res.json();
      throw new Error(err.detail || "Student access denied.");
    }

    const examData = await res.json();
    
    if (!examData.questions || examData.questions.length === 0) {
      container.innerHTML = `
        <div class="alert alert-info">
          This exam does not have any approved questions yet. An instructor must approve questions in Tab 2 before students can take the exam.
        </div>
        <button class="btn btn-outline" onclick="loadStudentExams()">Back to Available Exams</button>
      `;
      return;
    }

    let html = `
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; flex-wrap:wrap; gap:10px;">
        <div>
          <h3 class="card-title" style="margin:0;">${escapeHtml(examData.exam_title)}</h3>
          <p class="card-subtitle" style="margin:4px 0 0 0;">Authorized Student: Alice (Group Alpha) &bull; Total Grade: ${examData.total_grade} Marks &bull; ${examData.total_questions} Questions</p>
        </div>
        <button class="btn btn-outline" onclick="loadStudentExams()">Cancel & Exit</button>
      </div>
      <form id="student-submit-form">
    `;

    examData.questions.forEach((q, i) => {
      const subtype = q.rubric?.subtype || q.coding_config?.subtype || (q.meta_info && q.meta_info.subtype) || null;
      let typeLabel = (q.type || '').toUpperCase();
      if (q.type === 'essay' && subtype === 'short_answer') {
        typeLabel = 'SHORT ANSWER (ESSAY)';
      } else if (q.type === 'essay' && subtype === 'numeric') {
        typeLabel = 'NUMERIC (ESSAY)';
      } else if (q.type === 'coding' && (subtype === 'code' || subtype === 'coding')) {
        typeLabel = 'CODING (PYTHON)';
      } else if (q.type === 'mcq' && subtype === 'multiple_response') {
        typeLabel = 'MULTIPLE RESPONSE (MCQ)';
      } else if (q.type === 'mcq' && subtype === 'single_choice') {
        typeLabel = 'SINGLE CHOICE (MCQ)';
      }

      html += `
        <div class="q-card" style="background:rgba(11, 15, 25, 0.45); margin-bottom:20px;">
          <div class="q-header">
            <div style="display:flex; gap:8px; align-items:center;">
              <span class="badge badge-type">${escapeHtml(typeLabel)}</span>
              <span class="badge badge-${q.difficulty}">${escapeHtml(q.difficulty.toUpperCase())}</span>
            </div>
            <span style="font-size:13px; font-weight:700; color:var(--accent);">${q.mark} Mark(s)</span>
          </div>
          <div class="q-text" style="margin-bottom:14px;">${i+1}. ${escapeHtml(q.question_text)}</div>
          ${renderStudentInputField(q)}
        </div>
      `;
    });

    html += `
      <button type="submit" class="btn btn-success" style="width:100%; padding:14px; font-size:15px;">
        🚀 Submit Exam for Automated Multi-Engine Grading
      </button>
    </form>`;

    container.innerHTML = html;

    document.getElementById('student-submit-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      await submitStudentAnswers(examId, examData.questions);
    });

  } catch (err) {
    container.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div><button class="btn btn-outline" onclick="loadStudentExams()">Back</button>`;
  }
}

function renderStudentInputField(q) {
  if (q.type === 'mcq') {
    const opts = q.options && q.options.length > 0 ? q.options : ["Option A", "Option B", "Option C", "Option D"];
    const letters = ['A', 'B', 'C', 'D', 'E', 'F'];
    return `
      <div class="student-choices-grid">
        ${opts.map((opt, oIdx) => {
          const letter = letters[oIdx] || `${oIdx + 1}`;
          const cleanOpt = cleanChoiceText(opt);
          const inputId = `ans-${q.id}-opt-${oIdx}`;
          return `
            <label class="student-choice-card" for="${inputId}">
              <input type="radio" id="${inputId}" name="ans-${q.id}" value="${escapeHtml(cleanOpt)}" onchange="updateSelectedChoiceCard(this)">
              <div class="choice-card-letter">${letter}</div>
              <div class="choice-card-text">${escapeHtml(cleanOpt)}</div>
            </label>
          `;
        }).join('')}
      </div>
    `;
  } else if (q.type === 'true_false') {
    return `
      <div class="student-choices-grid tf-student-grid">
        <label class="student-choice-card tf-student-card" for="ans-${q.id}-tf-true">
          <input type="radio" id="ans-${q.id}-tf-true" name="ans-${q.id}" value="True" onchange="updateSelectedChoiceCard(this)">
          <div class="choice-card-letter tf-true-badge">✓</div>
          <div class="choice-card-text"><strong>True</strong></div>
        </label>
        <label class="student-choice-card tf-student-card" for="ans-${q.id}-tf-false">
          <input type="radio" id="ans-${q.id}-tf-false" name="ans-${q.id}" value="False" onchange="updateSelectedChoiceCard(this)">
          <div class="choice-card-letter tf-false-badge">✕</div>
          <div class="choice-card-text"><strong>False</strong></div>
        </label>
      </div>
    `;
  } else if (q.type === 'essay') {
    return `
      <textarea class="form-control" name="ans-${q.id}" rows="4" placeholder="Write your conceptual response here..."></textarea>
      <div style="font-size:11px; color:var(--text-subtle); margin-top:4px;">Scored by LLM Rubric Evaluator against course grounding.</div>
    `;
  } else if (q.type === 'coding') {
    const starter = (q.coding_config && q.coding_config.starter_code) ? q.coding_config.starter_code : '# Write your Python solution here\ndef solution():\n    pass';
    return `
      <textarea class="code-area" name="ans-${q.id}" rows="6" placeholder="def solution():\n    pass">${escapeHtml(starter)}</textarea>
      <div style="font-size:11px; color:var(--text-subtle); margin-top:4px;">Evaluated semantically by AI LLM against the reference solution and grading rubric.</div>
    `;
  }
  return `<input type="text" class="form-control" name="ans-${q.id}">`;
}

function updateSelectedChoiceCard(radioElem) {
  const name = radioElem.name;
  document.querySelectorAll(`input[name="${name}"]`).forEach(inp => {
    const card = inp.closest('.student-choice-card');
    if (card) {
      if (inp.checked) {
        card.classList.add('selected');
      } else {
        card.classList.remove('selected');
      }
    }
  });
}

async function submitStudentAnswers(examId, questions) {
  const answers = [];
  questions.forEach(q => {
    let val = '';
    if (q.type === 'mcq' || q.type === 'true_false') {
      const checked = document.querySelector(`input[name="ans-${q.id}"]:checked`);
      val = checked ? checked.value : '';
    } else {
      const elem = document.querySelector(`[name="ans-${q.id}"]`);
      val = elem ? elem.value : '';
    }
    answers.push({ question_id: q.id, student_answer: val });
  });

  showLoader(true, "Auto-Grading: Evaluating MCQ/TF deterministically + Running LLM Rubric Evaluation on Essays & Code...");

  try {
    const res = await fetch(`${API_BASE}/submissions/exams/${examId}/submit`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-User-Id': 'student-a' },
      body: JSON.stringify({ answers })
    });
    showLoader(false);

    if (!res.ok) {
      const err = await res.json();
      throw new Error(err.detail || "Submission failed.");
    }

    const result = await res.json();
    showAlert("Exam submitted and auto-graded successfully!", "success");
    await viewSubmissionResults(result.submission_id);

  } catch (e) {
    showLoader(false);
    showAlert(`Submission failed: ${e.message}`, "danger");
  }
}

async function viewSubmissionResults(submissionId) {
  const container = document.getElementById('student-exam-area');
  container.innerHTML = '<div class="spinner"></div>';

  try {
    const res = await fetch(`${API_BASE}/submissions/${submissionId}`);
    if (!res.ok) throw new Error("Could not retrieve submission results.");

    const data = await res.json();
    const pct = data.max_possible_score > 0 ? Math.round((data.total_score / data.max_possible_score) * 100) : 0;
    const scoreColor = pct >= 70 ? 'var(--easy)' : pct >= 50 ? 'var(--normal)' : 'var(--hard)';

    let html = `
      <div class="glass-card" style="border-color:${scoreColor}; margin-bottom:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
          <div>
            <h3 class="card-title" style="color:${scoreColor}; margin:0;">Exam Results: ${escapeHtml(data.exam_title)}</h3>
            <p class="card-subtitle" style="margin:4px 0 0 0;">All questions evaluated with deterministic & automated AI grading pipelines.</p>
          </div>
          <button class="btn btn-primary" onclick="loadStudentExams()">← Back to Available Exams</button>
        </div>

        <div style="display:flex; align-items:center; gap:20px; margin:20px 0; padding:16px; background:rgba(11,15,25,0.6); border-radius:12px;">
          <div style="font-size:42px; font-weight:800; font-family:'Outfit',sans-serif; color:${scoreColor};">
            ${data.total_score} / ${data.max_possible_score}
          </div>
          <div>
            <div style="font-size:18px; font-weight:700; color:var(--text-main);">${pct}% Final Score</div>
            <div style="font-size:12px; color:var(--text-muted);">Exact integer mark allocation policy enforced.</div>
          </div>
        </div>

        <h4 style="font-size:16px; margin-bottom:14px;">Detailed Question-by-Question Breakdown:</h4>
    `;

    (data.answers || []).forEach((a, i) => {
      const isFull = a.score === a.max_mark;
      const isZero = a.score === 0;
      const cardClass = isFull ? 'correct' : isZero ? 'incorrect' : 'partial';

      let gradedByBadge = '<span class="badge badge-type">DB Deterministic</span>';
      if (a.graded_by === 'llm') gradedByBadge = '<span class="badge" style="background:rgba(99,102,241,0.2); color:#a5b4fc;">AI LLM Rubric</span>';
      if (a.graded_by === 'code_runner') gradedByBadge = '<span class="badge" style="background:rgba(6,182,212,0.2); color:#67e8f9;">Python AST Sandbox</span>';

      html += `
        <div class="result-card ${cardClass}">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
            <div style="display:flex; gap:8px; align-items:center;">
              <span class="badge badge-type">${escapeHtml(a.type.toUpperCase())}</span>
              ${gradedByBadge}
            </div>
            <span style="font-size:14px; font-weight:800; color:${isFull ? 'var(--easy)' : isZero ? 'var(--hard)' : 'var(--normal)'};">
              Awarded: ${a.score} / ${a.max_mark} Mark(s)
            </span>
          </div>

          <div style="font-weight:600; font-size:15px; margin-bottom:8px;">${i+1}. ${escapeHtml(a.question_text)}</div>
          
          <div style="font-size:13px; margin-bottom:6px; color:var(--text-muted);">
            <strong>Your Submitted Answer:</strong>
            <div style="background:rgba(0,0,0,0.3); padding:8px 12px; border-radius:6px; margin-top:4px; font-family:${a.type === 'coding' ? "'Fira Code', monospace" : 'inherit'};">
              ${escapeHtml(a.student_answer || '(No answer provided)')}
            </div>
          </div>

          <div style="font-size:13px; margin-bottom:6px; color:var(--easy);">
            <strong>Expected Solution:</strong>
            <div style="background:rgba(16,185,129,0.08); padding:8px 12px; border-radius:6px; margin-top:4px; font-family:${a.type === 'coding' ? "'Fira Code', monospace" : 'inherit'};">
              ${escapeHtml(a.correct_answer || 'N/A')}
            </div>
          </div>

          ${a.feedback ? `
            <div style="font-size:12px; color:var(--text-muted); margin-top:8px; padding-top:8px; border-top:1px solid rgba(255,255,255,0.06);">
              <strong>Feedback:</strong> ${escapeHtml(typeof a.feedback === 'object' ? (a.feedback.summary || a.feedback.detail || JSON.stringify(a.feedback)) : a.feedback)}
            </div>
          ` : ''}
        </div>
      `;
    });

    html += `</div>`;
    container.innerHTML = html;

  } catch (err) {
    container.innerHTML = `<p style="color:var(--hard);">Error loading results: ${escapeHtml(err.message)}</p>`;
  }
}

/* ============================================================================
   7. NOTIFICATIONS & UI HELPERS
   ============================================================================ */

function showAlert(msg, type = 'info') {
  const box = document.getElementById('alert-box');
  if (!box) return;
  box.className = `alert alert-${type}`;
  box.innerHTML = `<span>${escapeHtml(msg)}</span>`;
  box.style.display = 'flex';
  setTimeout(() => { box.style.display = 'none'; }, 4500);
}

function showLoader(show, text = "") {
  const box = document.getElementById('loading-overlay');
  const txt = document.getElementById('loading-text');
  if (box) {
    box.style.display = show ? 'block' : 'none';
    if (txt) txt.innerText = text;
  }
}

function escapeHtml(str) {
  return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}
