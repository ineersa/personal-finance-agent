"""Layout for PDF reports: see reports.md. Text is escaped, numbers get two decimals."""
import base64
import html
import io
from decimal import Decimal

import matplotlib.pyplot as plt
from weasyprint import HTML

GREEN, INK, GREY, LINE = "#1f6f50", "#1d2321", "#66706c", "#d9dedb"
SERIES = [GREEN, "#c98a2b", "#3f6fa8", "#a04f6b", "#7a7f3a", "#5b5f97"]
plt.rcParams.update({"font.family": ["Inter", "DejaVu Sans"], "font.size": 9, "text.color": INK, "axes.edgecolor": LINE,
                     "axes.labelcolor": GREY, "xtick.color": GREY, "ytick.color": INK, "axes.spines.top": False,
                     "axes.spines.right": False, "svg.fonttype": "none", "text.parse_math": False})
CSS = f"""
@page {{ size: A4; margin: 20mm 18mm 22mm; @bottom-left {{ content: string(title); color: {GREY}; font: 8pt Inter; }}
         @bottom-right {{ content: "Page " counter(page) " of " counter(pages); color: {GREY}; font: 8pt Inter; }} }}
body {{ margin: 0; color: {INK}; font: 10pt/1.5 Inter, sans-serif; }}
h1 {{ string-set: title content(); margin: 0; font-size: 22pt; line-height: 1.2; letter-spacing: -.02em; }}
.scope {{ margin: 2mm 0 7mm; padding-bottom: 5mm; border-bottom: .6mm solid {GREEN}; color: {GREY}; }}
h2 {{ margin: 8mm 0 2.5mm; font-size: 13pt; break-after: avoid; }}
p {{ margin: 0 0 3mm; orphans: 3; widows: 3; }}
.figures {{ display: flex; gap: 4mm; margin-bottom: 6mm; break-inside: avoid; }}
.figures div {{ flex: 1; padding: 3.5mm 4mm; border-radius: 2mm; background: #eff5f2; }}
.figures span {{ display: block; color: {GREY}; font-size: 8.5pt; }}
.figures strong {{ font-size: 14pt; }}
table {{ width: 100%; margin-bottom: 5mm; border-collapse: collapse; font-size: 9pt; line-height: 1.4; }}
th {{ padding: 1.8mm 2mm; border-bottom: .4mm solid {INK}; text-align: left; font-weight: 600; }}
td {{ padding: 1.2mm 2mm; border-bottom: .2mm solid {LINE}; vertical-align: top; overflow-wrap: break-word; }}
tr {{ break-inside: avoid; }}
.number {{ text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }}
.total td {{ border-top: .4mm solid {INK}; border-bottom: 0; font-weight: 600; break-before: avoid; }}
figure {{ margin: 0 0 5mm; break-inside: avoid; }}
figure img {{ width: 100%; }}
.note {{ margin-top: 7mm; padding: 3mm 4mm; border-left: 1mm solid {GREEN}; background: #f6f8f7; font-size: 9pt; break-inside: avoid; }}
"""


def _plain(value):
    """Plain Python values: pandas and SQL also give NumPy numbers, Decimal and NaN."""
    value = value.item() if hasattr(value, "item") else value
    value = float(value) if isinstance(value, Decimal) else value
    return None if value != value else value


def _text(value):
    if isinstance(value, float):
        return f"{value:,.2f}"
    return "" if value is None else html.escape(str(value))


def heading(text):
    return f"<h2>{_text(text)}</h2>"


def text(value):
    return f"<p>{_text(value)}</p>"


def note(value):
    return f'<div class="note">{_text(value)}</div>'


def figures(pairs):
    """Two to four key figures: [("Spent", "CAD 1,041.84"), ...]."""
    return '<div class="figures">' + "".join(f"<div><span>{_text(k)}</span><strong>{_text(v)}</strong></div>" for k, v in pairs) + "</div>"


def table(headers, rows, total=None):
    """Money as float, counts as int; both are aligned right. total="Total" adds a row with the sum of each of these columns."""
    rows = [[_plain(cell) for cell in row] for row in rows]
    right = [any(isinstance(row[i], (int, float)) for row in rows) and not (total and i == 0) for i in range(len(headers))]

    def line(cells, tag="td", name=""):
        return f'<tr class="{name}">' + "".join(f'<{tag}{" class=number" if r else ""}>{_text(c)}</{tag}>' for c, r in zip(cells, right)) + "</tr>"

    body = "".join(line(row) for row in rows)
    if total:
        body += line([sum(row[i] or 0 for row in rows) if r else total if i == 0 else None for i, r in enumerate(right)], name="total")
    return f"<table><thead>{line(headers, 'th')}</thead><tbody>{body}</tbody></table>"


def _figure(fig, alt):
    out = io.BytesIO()
    fig.savefig(out, format="svg")
    plt.close(fig)
    return f'<figure><img alt="{_text(alt)}" src="data:image/svg+xml;base64,{base64.b64encode(out.getvalue()).decode()}"></figure>'


def bars(labels, values, unit, other="Other"):
    """Horizontal bars, largest first, for categories. More than ten: the smallest become one last bar."""
    pairs = [(_plain(value), str(label)) for value, label in zip(values, labels, strict=True)]
    if not pairs or any(value is None for value, _ in pairs):
        raise ValueError("bars needs a value for every label")
    pairs.sort()
    if len(pairs) > 10:
        pairs = [(sum(value for value, _ in pairs[:-9]), f"{other} ({len(pairs) - 9})"), *pairs[-9:]]
    fig, ax = plt.subplots(figsize=(6.85, 0.3 + 0.23 * len(pairs)), layout="constrained")
    drawn = ax.barh(range(len(pairs)), [value for value, _ in pairs], color=GREEN, height=0.62)
    ax.set_yticks(range(len(pairs)), [label if len(label) < 46 else label[:44] + "…" for _, label in pairs])
    ax.bar_label(drawn, fmt="{:,.2f}", padding=4, color=GREY, fontsize=8)
    ax.margins(x=0.14, y=0.02)
    ax.xaxis.set_visible(False)
    ax.spines["bottom"].set_visible(False)
    ax.tick_params(left=False)
    return _figure(fig, f"Bar chart, {unit}")


def lines(labels, series, unit):
    """One line for each of up to six series over months: {"Spent": [...], "Income": [...]}. None leaves a gap."""
    if not labels or not 0 < len(series) <= len(SERIES):
        raise ValueError("lines needs labels and one to six series")
    labels = [str(label) for label in labels]
    fig, ax = plt.subplots(figsize=(6.85, 2.8), layout="constrained")
    for color, (name, values) in zip(SERIES, series.items()):
        ax.plot(range(len(labels)), [float("nan") if _plain(v) is None else _plain(v) for v in values], color=color, marker="o", markersize=3.5, label=name)
    step = -(-len(labels) // max(1, 108 // (max(map(len, labels)) + 2)))  # as many as fit side by side
    ax.set_xticks(range(0, len(labels), step), labels[::step])
    ax.set_ylabel(unit)
    low, high = ax.get_ylim()
    ax.set_ylim(min(0, low), max(0, high) * 1.05)
    ax.yaxis.set_major_formatter("{x:,.10g}")
    ax.grid(axis="y", color=LINE, linewidth=0.6)
    ax.legend(frameon=False, loc="lower left", bbox_to_anchor=(0, 1), ncols=3)
    return _figure(fig, f"Line chart, {unit}")


def write(path, title, scope, *parts):
    """scope: the period, the currency and what is covered, in one line."""
    page = f"<html><head><title>{_text(title)}</title><style>{CSS}</style></head><body><h1>{_text(title)}</h1><p class=scope>{_text(scope)}</p>{''.join(parts)}</body></html>"
    pages = HTML(string=page).render()
    pages.write_pdf(path)
    print(path, len(pages.pages), "pages")
