import 'dart:typed_data';

import 'package:intl/intl.dart';
import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;

import '../../../core/util/format.dart';
import '../data/payroll_models.dart';

// The API has no payslip PDF endpoint, so the PDF is built on the device.
// The built-in PDF fonts lack the rupee glyph: amounts print as "Rs.".
final _money = NumberFormat('#,##,##0.00', 'en_IN');
String _rs(num v) => 'Rs. ${_money.format(v)}';

String payslipFileName(PayrollLine line, [EmployeeRef? emp]) {
  final e = emp ?? line.employee;
  final period = (line.year != null && line.month != null)
      ? periodKey(line.year!, line.month!)
      : line.id;
  return 'payslip-${e?.code.isNotEmpty == true ? '${e!.code}-' : ''}$period.pdf';
}

Future<Uint8List> buildPayslipPdf(PayrollLine line, {EmployeeRef? employee}) async {
  final emp = employee ?? line.employee;
  final doc = pw.Document();
  pw.Widget table(String title, List<PayItem> items, String totalLabel, num total) =>
      pw.Column(crossAxisAlignment: pw.CrossAxisAlignment.start, children: [
        pw.Text(title, style: pw.TextStyle(fontWeight: pw.FontWeight.bold)),
        pw.SizedBox(height: 4),
        for (final i in items)
          pw.Row(
              mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
              children: [pw.Text(i.name), pw.Text(_rs(i.amount))]),
        pw.Divider(),
        pw.Row(
            mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
            children: [
              pw.Text(totalLabel,
                  style: pw.TextStyle(fontWeight: pw.FontWeight.bold)),
              pw.Text(_rs(total),
                  style: pw.TextStyle(fontWeight: pw.FontWeight.bold)),
            ]),
      ]);

  doc.addPage(pw.Page(
    pageFormat: PdfPageFormat.a4,
    margin: const pw.EdgeInsets.all(36),
    build: (_) => pw.Column(crossAxisAlignment: pw.CrossAxisAlignment.start, children: [
      pw.Text('EITF Payslip',
          style: pw.TextStyle(fontSize: 22, fontWeight: pw.FontWeight.bold)),
      pw.SizedBox(height: 4),
      pw.Text([
        if (line.year != null && line.month != null)
          monthLabel(line.year!, line.month!),
        if (emp != null) '${emp.code} ${emp.name}'.trim(),
        if (emp?.department != null) emp!.department!,
      ].join('  |  ')),
      pw.SizedBox(height: 16),
      pw.Row(crossAxisAlignment: pw.CrossAxisAlignment.start, children: [
        pw.Expanded(
            child: table('Earnings', line.earnings, 'Gross earnings', line.gross)),
        pw.SizedBox(width: 24),
        pw.Expanded(
            child: table('Deductions', line.deductions, 'Total deductions',
                line.totalDeductions)),
      ]),
      pw.SizedBox(height: 20),
      pw.Container(
        padding: const pw.EdgeInsets.all(10),
        decoration: pw.BoxDecoration(border: pw.Border.all()),
        child: pw.Row(
            mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
            children: [
              pw.Text('Net salary',
                  style: pw.TextStyle(fontSize: 14, fontWeight: pw.FontWeight.bold)),
              pw.Text(_rs(line.net),
                  style: pw.TextStyle(fontSize: 14, fontWeight: pw.FontWeight.bold)),
            ]),
      ),
      pw.SizedBox(height: 8),
      pw.Text(line.isPaid ? 'Paid on ${fmtDate(line.paidAt)}' : 'Unpaid'),
    ]),
  ));
  return doc.save();
}
