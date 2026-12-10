{{--
    Keeps the Factory → Production Line → Machine dropdowns of one form in step:
    the line list shows only lines of the chosen factory, and the machine list
    only machines of the chosen line (or of the chosen factory when no line is
    chosen). Options need data-factory (lines and machines) and data-line (machines).
    Usage: @include('partials.location-filter', ['form' => '#my-form'])
--}}
<script>
    (function () {
        const form = document.querySelector(@json($form));
        if (!form) return;

        const factory = form.querySelector('select[name="factory_id"]');
        const line = form.querySelector('select[name="production_line_id"]');
        const machine = form.querySelector('select[name="machine_id"]');

        function apply(select, keep) {
            if (!select) return;
            for (const option of select.options) {
                if (!option.value) continue;
                const visible = keep(option);
                option.hidden = !visible;
                option.disabled = !visible;
            }
            const current = select.options[select.selectedIndex];
            if (current && current.disabled) select.value = '';
        }

        function filterMachines() {
            const factoryId = factory ? factory.value : '';
            const lineId = line ? line.value : '';
            apply(machine, (option) => {
                if (lineId) return option.dataset.line === lineId;
                if (factoryId) return option.dataset.factory === factoryId;
                return true;
            });
        }

        function filterLines() {
            const factoryId = factory ? factory.value : '';
            apply(line, (option) => !factoryId || option.dataset.factory === factoryId);
            filterMachines();
        }

        factory && factory.addEventListener('change', filterLines);
        line && line.addEventListener('change', filterMachines);
        filterLines();
    })();
</script>
