/* ------------------------------------------------------------------------------
  squirrel-gui editpackagedialog.h
  "Edit package information…": name, description, license, README, changes and
  notes. The dialog only collects the values; MainWindow sends them to the
  package worker, which writes them into the package.
  ------------------------------------------------------------------------------ */

#ifndef EDITPACKAGEDIALOG_H
#define EDITPACKAGEDIALOG_H

#include <QDialog>

#include "packagesnapshot.h"

class QLabel;
class QLineEdit;
class QPlainTextEdit;
class QPushButton;
class QTabWidget;

class EditPackageDialog : public QDialog {
    Q_OBJECT
public:
    /* startTab: "readme", "changes" or "notes" opens that tab; anything else opens README */
    EditPackageDialog(const PackageInfo &info, const QString &path, const QString &startTab = QString(), QWidget *parent = nullptr);
    PackageInfo Info() const;

public slots:
    void reject() override;

private:
    void UpdateState();

    PackageInfo original;
    QLineEdit *name;
    QPlainTextEdit *description;
    QPlainTextEdit *license;
    QTabWidget *tabs;
    QPlainTextEdit *readme;
    QPlainTextEdit *changes;
    QPlainTextEdit *notes;
    QLabel *notesStatus;
    QPushButton *saveButton;
};

#endif // EDITPACKAGEDIALOG_H
