/* ------------------------------------------------------------------------------
  squirrel-gui objecteditdialog.h
  Edit a subject, study or series. One input per field, grouped in sections,
  with the checks the library would make (required ID, unique ID or number,
  whole numbers, dates) done as the user types. Only changed fields are sent.
  ------------------------------------------------------------------------------ */

#ifndef OBJECTEDITDIALOG_H
#define OBJECTEDITDIALOG_H

#include <QDialog>

#include "objectedit.h"

class QLabel;
class QPushButton;
class QWidget;

class ObjectEditDialog : public QDialog {
    Q_OBJECT
public:
    ObjectEditDialog(const ObjectEdit &edit, QWidget *parent = nullptr);
    ObjectEdit Result() const;      /* the edit with changes filled in */

public slots:
    void reject() override;

private:
    struct Row {
        EditField field;
        QWidget *input = nullptr;
        QLabel *label = nullptr;
        QLabel *error = nullptr;
    };

    QString ValueOf(const Row &r) const;
    QString Problem(const Row &r, const QString &value) const;
    PropList Changes() const;
    void UpdateState();

    ObjectEdit edit;
    QList<Row> rows;
    QLabel *moveNote;
    QPushButton *saveButton;
};

#endif // OBJECTEDITDIALOG_H
