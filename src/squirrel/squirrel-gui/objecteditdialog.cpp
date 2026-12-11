/* ------------------------------------------------------------------------------
  squirrel-gui objecteditdialog.cpp
  ------------------------------------------------------------------------------ */

#include "objecteditdialog.h"

#include <QComboBox>
#include <QDialogButtonBox>
#include <QDir>
#include <QGridLayout>
#include <QFrame>
#include <QLabel>
#include <QLineEdit>
#include <QMessageBox>
#include <QPlainTextEdit>
#include <QPushButton>
#include <QRegularExpression>
#include <QScrollArea>
#include <QVBoxLayout>

#include "partialdate.h"
#include "theme.h"

namespace {
QLabel *Muted(const QString &text) {
    auto *l = new QLabel(text);
    l->setForegroundRole(QPalette::PlaceholderText);
    l->setWordWrap(true);
    return l;
}

QLabel *SectionLabel(const QString &text) {
    auto *l = new QLabel(text.toUpper());
    QFont f = l->font();
    f.setPointSizeF(f.pointSizeF() * 0.85);
    f.setWeight(QFont::DemiBold);
    f.setLetterSpacing(QFont::PercentageSpacing, 106);
    l->setFont(f);
    l->setForegroundRole(QPalette::PlaceholderText);
    return l;
}

QString KindName(NodeKind k) {
    switch (k) {
        case NodeKind::Subject: return "subject";
        case NodeKind::Study: return "study";
        case NodeKind::Series: return "series";
        default: return "object";
    }
}

bool IsDateField(const EditField &f) {
    return f.type == FieldType::Date || f.type == FieldType::DateTime;
}

/* a date field's value as the library will store it, so 1990 and 1990-00-00
   do not count as a change */
QString Canonical(const EditField &f, const QString &v) {
    if (!IsDateField(f))
        return v;
    bool ok = true;
    const QString n = PartialDate::Normalize(v, &ok);
    return ok ? n : v;
}
} // namespace

ObjectEditDialog::ObjectEditDialog(const ObjectEdit &e, QWidget *parent) : QDialog(parent), edit(e) {
    setWindowTitle("Edit " + KindName(edit.kind));
    setModal(true);
    resize(620, 720);

    auto *v = new QVBoxLayout(this);
    v->setSpacing(10);

    auto *title = new QLabel("Edit " + edit.title);
    QFont tf = title->font();
    tf.setPointSizeF(tf.pointSizeF() * 1.2);
    tf.setWeight(QFont::DemiBold);
    title->setFont(tf);
    title->setWordWrap(true);
    auto *pathLabel = Muted(QDir::toNativeSeparators(edit.path));
    pathLabel->setTextInteractionFlags(Qt::TextSelectableByMouse);
    v->addWidget(title);
    v->addWidget(pathLabel);

    /* fields, in a scroll area so long forms fit small screens */
    auto *scroll = new QScrollArea;
    scroll->setWidgetResizable(true);
    scroll->setFrameShape(QFrame::NoFrame);
    auto *body = new QWidget;
    /* one grid for every section, so the label column lines up */
    auto *grid = new QGridLayout(body);
    grid->setContentsMargins(0, 4, 8, 4);
    grid->setHorizontalSpacing(12);
    grid->setVerticalSpacing(6);
    grid->setColumnStretch(1, 1);
    QString section;
    int gridRow = 0;

    for (const EditField &f : edit.fields) {
        if (gridRow == 0 || f.section != section) {
            section = f.section;
            if (gridRow > 0)
                grid->setRowMinimumHeight(gridRow++, 10);
            grid->addWidget(SectionLabel(section), gridRow++, 0, 1, 2);
        }

        Row r;
        r.field = f;
        r.label = new QLabel(f.label + (f.identity ? " *" : ""));
        r.label->setToolTip(f.help);

        switch (f.type) {
            case FieldType::MultiLine: {
                auto *t = new QPlainTextEdit(f.value);
                t->setTabChangesFocus(true);
                t->setFixedHeight(t->fontMetrics().lineSpacing() * 4 + 12);
                connect(t, &QPlainTextEdit::textChanged, this, &ObjectEditDialog::UpdateState);
                r.input = t;
                break;
            }
            case FieldType::Choice: {
                auto *c = new QComboBox;
                c->setEditable(f.freeChoice);
                c->setSizePolicy(QSizePolicy::Expanding, QSizePolicy::Fixed);
                QStringList choices = f.choices;
                if (!choices.contains(f.value))
                    choices.prepend(f.value);
                for (const QString &ch : choices)
                    c->addItem(ch.isEmpty() && !f.freeChoice ? "(none)" : ch, ch);
                c->setCurrentIndex(choices.indexOf(f.value));
                if (f.freeChoice)
                    connect(c, &QComboBox::currentTextChanged, this, &ObjectEditDialog::UpdateState);
                else
                    connect(c, &QComboBox::currentIndexChanged, this, &ObjectEditDialog::UpdateState);
                r.input = c;
                break;
            }
            default: {
                auto *l = new QLineEdit(f.value);
                if (f.type == FieldType::Date)
                    l->setPlaceholderText("YYYY-MM-DD, YYYY-MM or YYYY");
                else if (f.type == FieldType::DateTime)
                    l->setPlaceholderText("YYYY-MM-DD HH:MM:SS, YYYY-MM-DD, YYYY-MM or YYYY");
                else if (f.type == FieldType::List)
                    l->setPlaceholderText("Comma separated");
                connect(l, &QLineEdit::textChanged, this, &ObjectEditDialog::UpdateState);
                r.input = l;
                break;
            }
        }
        r.input->setToolTip(f.help);
        r.label->setBuddy(r.input);
        /* top-aligned (the error line can grow the row), so line the text up with the input's */
        const int nudge = (r.input->sizeHint().height() - r.label->sizeHint().height()) / 2;
        if (f.type != FieldType::MultiLine && nudge > 0)
            r.label->setContentsMargins(0, nudge, 0, 0);

        r.error = new QLabel;
        r.error->setWordWrap(true);
        QPalette ep = r.error->palette();
        ep.setColor(QPalette::WindowText, Theme::IsDark() ? QColor("#F28B82") : QColor("#B3261E"));
        r.error->setPalette(ep);
        r.error->hide();

        auto *cell = new QWidget;
        auto *cv = new QVBoxLayout(cell);
        cv->setContentsMargins(0, 0, 0, 0);
        cv->setSpacing(2);
        cv->addWidget(r.input);
        cv->addWidget(r.error);
        grid->addWidget(r.label, gridRow, 0, Qt::AlignLeft | Qt::AlignTop);
        grid->addWidget(cell, gridRow++, 1);
        rows.append(r);
    }
    grid->setRowStretch(gridRow, 1);
    scroll->setWidget(body);
    v->addWidget(scroll, 1);

    moveNote = Muted(QString("Changing the %1 renames its folder in the package and moves its files. "
                             "That can take a while for a large package.")
                         .arg(edit.kind == NodeKind::Subject ? "subject ID" : KindName(edit.kind) + " number"));
    moveNote->hide();
    v->addWidget(moveNote);
    v->addWidget(Muted("* Required. Saving writes the changes into the package file."));

    auto *buttons = new QDialogButtonBox(QDialogButtonBox::Save | QDialogButtonBox::Cancel);
    saveButton = buttons->button(QDialogButtonBox::Save);
    connect(buttons, &QDialogButtonBox::accepted, this, &QDialog::accept);
    connect(buttons, &QDialogButtonBox::rejected, this, &ObjectEditDialog::reject);
    v->addWidget(buttons);

    UpdateState();
    if (!rows.isEmpty())
        rows.first().input->setFocus();
}

QString ObjectEditDialog::ValueOf(const Row &r) const {
    if (auto *t = qobject_cast<QPlainTextEdit *>(r.input))
        return t->toPlainText().trimmed();
    if (auto *c = qobject_cast<QComboBox *>(r.input))
        return (c->isEditable() ? c->currentText() : c->currentData().toString()).trimmed();
    if (auto *l = qobject_cast<QLineEdit *>(r.input))
        return l->text().trimmed();
    return QString();
}

/* why a value cannot be saved, or empty if it can */
QString ObjectEditDialog::Problem(const Row &r, const QString &v) const {
    const EditField &f = r.field;
    if (f.identity) {
        if (v.isEmpty())
            return "Required.";
        if (f.type == FieldType::Integer && v.toInt() < 1)
            return "Must be a whole number, 1 or greater.";
        if (v != f.value.trimmed() && edit.takenIdentities.contains(f.type == FieldType::Integer ? QString::number(v.toInt()) : v))
            return QString("Another %1 already uses %2.").arg(KindName(edit.kind), v);
    }
    if (v.isEmpty())
        return QString();
    switch (f.type) {
        case FieldType::Integer: {
            bool ok = false;
            v.toInt(&ok);
            return ok ? QString() : "Must be a whole number.";
        }
        case FieldType::Number: {
            bool ok = false;
            v.toDouble(&ok);
            return ok ? QString() : "Must be a number.";
        }
        case FieldType::Date: {
            bool ok = true;
            const PartialDate d = PartialDate::FromString(v, &ok);
            if (!ok)
                return "Use YYYY-MM-DD, or YYYY-MM or YYYY if the full date is not known.";
            return d.HasTime() ? "A date only, without a time." : QString();
        }
        case FieldType::DateTime:
            return PartialDate::IsValidString(v) ? QString() : "Use YYYY-MM-DD HH:MM:SS. The time is optional, and YYYY-MM or YYYY can be used if the date is not fully known.";
        default:
            return QString();
    }
}

PropList ObjectEditDialog::Changes() const {
    PropList changes;
    for (const Row &r : rows) {
        const QString v = Canonical(r.field, ValueOf(r));
        if (v != Canonical(r.field, r.field.value.trimmed()))
            changes.append({r.field.key, v});
    }
    return changes;
}

void ObjectEditDialog::UpdateState() {
    bool ok = true, identityChanged = false;
    for (Row &r : rows) {
        const QString v = ValueOf(r);
        const QString problem = Problem(r, v);
        r.error->setText(problem);
        r.error->setVisible(!problem.isEmpty());
        ok = ok && problem.isEmpty();
        const bool changed = Canonical(r.field, v) != Canonical(r.field, r.field.value.trimmed());
        QFont lf = r.label->font();
        lf.setWeight(changed ? QFont::DemiBold : QFont::Normal);
        r.label->setFont(lf);
        if (changed && r.field.identity)
            identityChanged = true;
    }
    moveNote->setVisible(identityChanged);
    saveButton->setEnabled(ok && !Changes().isEmpty());
}

ObjectEdit ObjectEditDialog::Result() const {
    ObjectEdit e = edit;
    e.changes = Changes();
    return e;
}

void ObjectEditDialog::reject() {
    if (!Changes().isEmpty()) {
        const auto answer = QMessageBox::question(this, "Discard changes", QString("Discard your changes to this %1?").arg(KindName(edit.kind)),
                                                  QMessageBox::Discard | QMessageBox::Cancel, QMessageBox::Cancel);
        if (answer != QMessageBox::Discard)
            return;
    }
    QDialog::reject();
}
