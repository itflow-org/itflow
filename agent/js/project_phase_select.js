/*
 * A Phase picker that follows its form's Project picker:
 *
 *   <div data-phase-field>
 *     <select name="project_phase_id" data-phase-project="#projectSelect" data-selected="4">
 *
 * When the project changes, its phases are fetched (ajax.php get_project_phases)
 * and put in the picker after its "- No phase -", and the field hides when the
 * project has none. What was picked stays when it is one of the new project's;
 * else data-selected (what the window was opened with), else no phase.
 * Delegated - a window opened twice binds nothing twice.
 */
(function () {
    'use strict';

    if (window.itflowProjectPhaseSelect) {
        return;
    }
    window.itflowProjectPhaseSelect = true;

    function load(select, project_id) {
        const field = select.closest('[data-phase-field]');
        const keep = select.value !== '0' ? select.value : (select.dataset.selected || '0');
        const fill = function (phases) {
            while (select.options.length > 1) {
                select.remove(1);
            }
            phases.forEach(function (phase) {
                const option = new Option(phase.name, phase.id);
                option.dataset.icon = 'fas fa-layer-group';
                option.dataset.description = phase.description || '';
                select.add(option);
            });
            select.value = phases.some(function (phase) { return String(phase.id) === keep; }) ? keep : '0';
            if (field) {
                field.hidden = phases.length === 0;
            }
        };
        if (!project_id || project_id === '0') {
            fill([]);
            return;
        }
        itflowGet('ajax.php', {get_project_phases: 'true', project_id: project_id}, function (data) {
            let response = {};
            try {
                response = JSON.parse(data);
            } catch (e) {
                response = {};
            }
            fill(response.phases || []);
        });
    }

    document.addEventListener('change', function (e) {
        const form = e.target.closest('form');
        if (!form) {
            return;
        }
        form.querySelectorAll('select[data-phase-project]').forEach(function (select) {
            if (e.target.matches(select.dataset.phaseProject)) {
                load(select, e.target.value);
            }
        });
    });
})();
