/* ------------------------------------------------------------------------------
  squirrel-gui objectedit.h
  Plain description of one object (subject, study or series) for the edit
  dialog. The worker fills it from the library object; the dialog shows one
  input per field and records which fields changed; the worker sends the
  changes to modify::UpdateObjectInPackage(), the same code path as
  `squirrel modify --operation update`.

  Field keys are the variable names that command accepts in --objectdata.
  ------------------------------------------------------------------------------ */

#ifndef OBJECTEDIT_H
#define OBJECTEDIT_H

#include <QList>
#include <QMetaType>
#include <QString>
#include <QStringList>

#include "packagesnapshot.h"

class squirrel;

enum class FieldType { Text, MultiLine, Integer, Number, Date, DateTime, List, Choice };

struct EditField {
    QString key;                /* --objectdata variable name, e.g. "SubjectID" */
    QString label;              /* "Subject ID" */
    QString section;            /* fields are grouped under section headings */
    FieldType type = FieldType::Text;
    QString value;              /* current value as text */
    QStringList choices;        /* Choice: the options */
    bool freeChoice = true;     /* Choice: other values may be typed */
    bool identity = false;      /* the object's ID/number: required, unique, moves files */
    QString help;               /* tooltip */
};

struct ObjectEdit {
    int node = -1;              /* snapshot node the edit started from */
    NodeKind kind = NodeKind::Subject;
    qint64 rowID = -1;
    QString title;              /* "Subject S1234", "Study 2 of S1234", ... */
    QString path;               /* package file, for the dialog header */

    /* how modify finds the object (its current identity) */
    QString subjectID;
    int studyNumber = 0;
    int seriesNumber = 0;

    QList<EditField> fields;
    QStringList takenIdentities; /* identity values used by siblings, to catch duplicates in the dialog */
    PropList changes;            /* filled by the dialog: key, new value */
};
Q_DECLARE_METATYPE(ObjectEdit)

/* fills e (kind and rowID set) from the package. Runs on the worker thread. */
bool LoadObjectEdit(squirrel *sqrl, ObjectEdit &e, QString &m);

/* "Key=value&Key=value", percent-encoded, as modify's --objectdata parser expects */
QString ObjectDataString(const PropList &changes);

#endif // OBJECTEDIT_H
