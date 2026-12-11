/* ------------------------------------------------------------------------------
  squirrel-gui editpackagedialog.cpp
  ------------------------------------------------------------------------------ */

#include "editpackagedialog.h"

#include <QDialogButtonBox>
#include <QDir>
#include <QFormLayout>
#include <QJsonDocument>
#include <QJsonParseError>
#include <QLabel>
#include <QLineEdit>
#include <QMessageBox>
#include <QPlainTextEdit>
#include <QPushButton>
#include <QTabWidget>
#include <QVBoxLayout>

namespace {
QLabel *Muted(const QString &text) {
    auto *l = new QLabel(text);
    l->setForegroundRole(QPalette::PlaceholderText);
    l->setWordWrap(true);
    return l;
}

QPlainTextEdit *TextEdit(const QString &text, int lines, bool mono) {
    auto *e = new QPlainTextEdit(text);
    e->setTabChangesFocus(true);
    if (mono) {
        QFont f("monospace");
        f.setStyleHint(QFont::Monospace);
        e->setFont(f);
    }
    if (lines > 0) {
        const int h = e->fontMetrics().lineSpacing() * lines + 2 * (e->frameWidth() + int(e->document()->documentMargin()));
        e->setFixedHeight(h);
    }
    return e;
}
} // namespace

EditPackageDialog::EditPackageDialog(const PackageInfo &info, const QString &path, const QString &startTab, QWidget *parent)
    : QDialog(parent), original(info) {
    original.name = original.name.trimmed();   /* Info() trims the name */
    setWindowTitle("Edit package information");
    setModal(true);
    resize(720, 640);

    auto *v = new QVBoxLayout(this);
    v->setSpacing(12);

    auto *title = new QLabel("Edit package information");
    QFont tf = title->font();
    tf.setPointSizeF(tf.pointSizeF() * 1.2);
    tf.setWeight(QFont::DemiBold);
    title->setFont(tf);
    auto *pathLabel = Muted(QDir::toNativeSeparators(path));
    pathLabel->setTextInteractionFlags(Qt::TextSelectableByMouse);
    v->addWidget(title);
    v->addWidget(pathLabel);

    auto *form = new QFormLayout;
    form->setLabelAlignment(Qt::AlignLeft | Qt::AlignTop);
    form->setFieldGrowthPolicy(QFormLayout::ExpandingFieldsGrow);
    name = new QLineEdit(info.name);
    name->setPlaceholderText("Package name");
    description = TextEdit(info.description, 3, false);
    license = TextEdit(info.license, 2, false);
    form->addRow("&Name", name);
    form->addRow("&Description", description);
    form->addRow("&License", license);
    v->addLayout(form);

    tabs = new QTabWidget;
    readme = TextEdit(info.readme, 0, true);
    readme->setPlaceholderText("README for the package. Markdown is shown formatted.");
    changes = TextEdit(info.changes, 0, true);
    changes->setPlaceholderText("Changes since the last release of this package.");
    auto *notesPage = new QWidget;
    auto *nv = new QVBoxLayout(notesPage);
    nv->setContentsMargins(0, 0, 0, 0);
    notes = TextEdit(info.notes, 0, true);
    notes->setPlaceholderText("Notes, usually JSON with \"import\", \"merge\" or \"export\" entries.");
    notesStatus = Muted(QString());
    nv->addWidget(notes, 1);
    nv->addWidget(notesStatus);
    tabs->addTab(readme, "&README");
    tabs->addTab(changes, "&Changes");
    tabs->addTab(notesPage, "N&otes");
    if (startTab == "changes")
        tabs->setCurrentIndex(1);
    else if (startTab == "notes")
        tabs->setCurrentIndex(2);
    v->addWidget(tabs, 1);

    v->addWidget(Muted("Saving writes these fields into the package file and sets the package date to the time of the save."));

    auto *buttons = new QDialogButtonBox(QDialogButtonBox::Save | QDialogButtonBox::Cancel);
    saveButton = buttons->button(QDialogButtonBox::Save);
    connect(buttons, &QDialogButtonBox::accepted, this, &QDialog::accept);
    connect(buttons, &QDialogButtonBox::rejected, this, &EditPackageDialog::reject);
    v->addWidget(buttons);

    connect(name, &QLineEdit::textChanged, this, &EditPackageDialog::UpdateState);
    for (QPlainTextEdit *e : {description, license, readme, changes, notes})
        connect(e, &QPlainTextEdit::textChanged, this, &EditPackageDialog::UpdateState);
    UpdateState();
    name->setFocus();
}

PackageInfo EditPackageDialog::Info() const {
    PackageInfo i;
    i.name = name->text().trimmed();
    i.description = description->toPlainText();
    i.license = license->toPlainText();
    i.readme = readme->toPlainText();
    i.changes = changes->toPlainText();
    i.notes = notes->toPlainText();
    return i;
}

void EditPackageDialog::UpdateState() {
    const PackageInfo cur = Info();
    const bool nameOk = !cur.name.isEmpty();
    saveButton->setEnabled(nameOk && cur != original);
    saveButton->setToolTip(nameOk ? QString() : "The package needs a name.");

    /* Notes is free text to the library, but other tools expect JSON, so say
       when it is not valid JSON without blocking the save */
    const QString n = cur.notes.trimmed();
    if (n.isEmpty()) {
        notesStatus->clear();
    }
    else {
        QJsonParseError err;
        QJsonDocument::fromJson(n.toUtf8(), &err);
        notesStatus->setText(err.error == QJsonParseError::NoError
                                 ? "Valid JSON."
                                 : QString("Not valid JSON (%1 at character %2). It can still be saved as text.").arg(err.errorString()).arg(err.offset));
    }
}

void EditPackageDialog::reject() {
    if (Info() != original) {
        const auto answer = QMessageBox::question(this, "Discard changes",
                                                  "Discard your changes to the package information?",
                                                  QMessageBox::Discard | QMessageBox::Cancel, QMessageBox::Cancel);
        if (answer != QMessageBox::Discard)
            return;
    }
    QDialog::reject();
}
