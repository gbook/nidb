/* ------------------------------------------------------------------------------
  squirrel-gui loadingdialog.h
  Progress while a package is read or saved. A read cannot be interrupted, so
  Cancel closes the dialog and the window discards the result when it arrives.
  A save has no Cancel button: stopping it part way could damage the package.
  ------------------------------------------------------------------------------ */

#ifndef LOADINGDIALOG_H
#define LOADINGDIALOG_H

#include <QDialog>

class QLabel;
class QPlainTextEdit;

class LoadingDialog : public QDialog {
    Q_OBJECT
public:
    LoadingDialog(const QString &path, QWidget *parent = nullptr,
                  const QString &heading = "Opening package", const QString &startStatus = "Reading…",
                  bool cancellable = true);
    void AppendLog(const QString &text);

public slots:
    void reject() override;

private:
    bool cancellable;
    QLabel *status;
    QPlainTextEdit *log;
};

#endif // LOADINGDIALOG_H
