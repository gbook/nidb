#ifndef SQUIRRELTYPES_H
#define SQUIRRELTYPES_H

#include <QString>
#include <QList>

enum FileMode { NewPackage, ExistingPackage };
enum PrintFormat { BasicList, FullList, List, Details, CSV, Tree };
enum DatasetType { DatasetID, DatasetBasic, DatasetFull };
enum ObjectType {
    Analysis,
    BehSeries,
    DataDictionary,
    DataDictionaryItem,
    DataStep,
    Experiment,
    GroupAnalysis,
    Intervention,
    Observation,
    Package,
    Params,
    Pipeline,
    Series,
    Study,
    Subject,
    UnknownObjectType
};

typedef QPair<QString, QString> QStringPair;
typedef QList<QStringPair> pairList;
typedef QHash<QString, QString> QStringHash;

struct infoQuery {
    bool debug;
    ObjectType object;
    QString subjectID;
    int studyNum;
    int seriesNum;
    DatasetType dataset;
    PrintFormat printFormat;
};

struct modification {
    QString operation;        /* possible values: add, remove, update, splitbymodality, removephi, renumber */
    ObjectType object;
    QString dataPath;         /* disk path to stage files from; supports directory, glob (e.g. /path/ *.dcm), or single file */
    QString objectData;       /* the object data, likely in URL style format */
    QString objectID;         /* object identifier string. Example: subject ID, experiment name, pipeline name, etc */
    QString subjectID;        /* parent subject ID, used for study/series/analysis/observation/intervention operations */
    QString objectDate;       /* DateStart of an existing observation or intervention, used with objectID to find it */
    QString itemID;           /* VariableName of a data dictionary item, or StepNumber of a pipeline data step */
    int studyNumber;          /* study number */
    int seriesNumber;         /* series number */
    int renumberDigits;       /* (renumber operation) number of digits in the new subject IDs */
    int renumberStartNum;     /* (renumber operation) starting number for new subject IDs */
    QString renumberPrefix;   /* (renumber operation) prefix string prepended to new subject IDs */
    bool renumberRandomize;   /* (renumber operation) true to randomize order before renumbering */
    bool recursive;           /* search dataPath recursively when it is a directory */
    QString phiDates = "year"; /* (removephi operation) "year": keep only the year of patient dates; "remove": blank them */
};

#endif // SQUIRRELTYPES_H
