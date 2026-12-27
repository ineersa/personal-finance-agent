import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['body', 'category', 'choices', 'sort', 'count'];

    connect() {
        this.collator = new Intl.Collator(undefined, { sensitivity: 'base' });
        const categories = new Map();
        for (const row of this.bodyTarget.rows) {
            if (row.dataset.categoryId) {
                categories.set(row.dataset.categoryId, row.querySelector('[data-category]').textContent);
            }
        }
        const options = [...categories].sort((a, b) => this.collator.compare(a[1], b[1]));
        this.choicesTarget.replaceChildren(...options.map(([id, name]) => new Option(name, id)));
        this.filter();
        this.sort();
    }

    filter() {
        const category = this.categoryTarget.selectedOptions[0];
        let visible = 0;
        for (const row of this.bodyTarget.rows) {
            row.hidden = !category.hasAttribute('data-all') && row.dataset.categoryId !== category.value;
            if (!row.hidden) ++visible;
        }
        this.countTarget.textContent = visible;
    }

    sort() {
        const { field, direction } = this.sortTarget.selectedOptions[0].dataset;
        const rows = Array.from(this.bodyTarget.rows, row => {
            const cell = field && row.querySelector(`[data-${field}]`);
            const key = cell && !cell.hasAttribute('data-empty') ? cell.textContent : '';
            return { row, key };
        });
        rows.sort((a, b) => (field && direction * this.collator.compare(a.key, b.key))
            || a.row.dataset.order - b.row.dataset.order);
        this.bodyTarget.replaceChildren(...rows.map(({ row }) => row));
    }
}
