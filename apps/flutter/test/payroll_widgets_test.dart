import 'package:eitf_hrms/core/util/format.dart';
import 'package:eitf_hrms/features/payroll/data/payroll_models.dart';
import 'package:eitf_hrms/features/payroll/presentation/payslip_view.dart';
import 'package:eitf_hrms/features/payroll/presentation/run_lines_table.dart';
import 'package:eitf_hrms/features/payroll/presentation/tax_opening_page.dart';
import 'package:eitf_hrms/features/reports/presentation/reports_page.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

PayrollLine line({String id = 'l1', bool paid = false, num net = 1234567.5}) =>
    PayrollLine(
      id: id,
      gross: 1500000,
      totalDeductions: 265432.5,
      net: net,
      lopDays: 2,
      attendanceDays: 24,
      paidAt: paid ? DateTime(2026, 5, 2) : null,
      paidAmount: paid ? net : null,
      year: 2026,
      month: 4,
      employee:
          const EmployeeRef(code: 'E1', name: 'Asha Rao', department: 'Tech'),
      earnings: const [
        PayItem(code: 'BASIC', name: 'Basic', amount: 900000),
        PayItem(code: 'HRA', name: 'HRA', amount: 600000),
      ],
      deductions: const [
        PayItem(code: 'PF', name: 'Provident Fund', amount: 21600),
        PayItem(code: 'TDS', name: 'TDS', amount: 243832.5),
      ],
    );

Widget host(Widget child) =>
    MaterialApp(home: Scaffold(body: SingleChildScrollView(child: child)));

void setSize(WidgetTester tester, double w) {
  tester.view.physicalSize = Size(w, 900);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
}

void main() {
  test('inr uses Indian grouping and rupee sign', () {
    expect(inr(1234567.5), '₹12,34,567.50');
    expect(inr(0), '₹0.00');
    expect(inr(100000), '₹1,00,000.00');
    expect(financialYearOf(2026, 3), '2025-26');
    expect(financialYearOf(2026, 4), '2026-27');
  });

  testWidgets('payslip renders INR amounts, totals and net', (tester) async {
    setSize(tester, 1200);
    await tester.pumpWidget(host(PayslipView(line: line())));
    expect(find.text('₹9,00,000.00'), findsOneWidget); // Basic
    expect(find.text('₹6,00,000.00'), findsOneWidget); // HRA
    expect(find.text('₹15,00,000.00'), findsNWidgets(2)); // gross total + summary
    expect(find.text('₹2,65,432.50'), findsOneWidget); // total deductions
    expect(find.byKey(const Key('payslip-net')), findsOneWidget);
    expect(find.text('₹12,34,567.50'), findsOneWidget);
    expect(find.text('₹2,43,832.50'), findsNWidgets(2)); // TDS line + summary
    expect(find.text('Unpaid'), findsOneWidget);
    expect(find.textContaining('April 2026'), findsOneWidget);
  });

  testWidgets('payslip shows paid status', (tester) async {
    setSize(tester, 1200);
    await tester.pumpWidget(host(PayslipView(line: line(paid: true))));
    expect(find.textContaining('Paid 2 May 2026'), findsOneWidget);
  });

  testWidgets('run detail table shows deduction columns and opens a line',
      (tester) async {
    setSize(tester, 2400);
    PayrollLine? opened;
    PayrollLine? paid;
    await tester.pumpWidget(host(RunLinesTable(
      lines: [line(), line(id: 'l2', paid: true)],
      onOpen: (l) => opened = l,
      onMarkPaid: (l) => paid = l,
    )));
    for (final h in [
      'Employee',
      'Gross',
      'PF',
      'ESI',
      'PT',
      'TDS',
      'LOP days',
      'Net'
    ]) {
      expect(find.text(h), findsOneWidget);
    }
    expect(find.text('E1 Asha Rao'), findsNWidgets(2));
    expect(find.text('₹21,600.00'), findsNWidgets(2));
    await tester.tap(find.text('Mark paid'));
    expect(paid?.id, 'l1');
    await tester.tap(find.text('E1 Asha Rao').first);
    expect(opened?.id, 'l1');
  });

  testWidgets('run lines render as cards on a phone', (tester) async {
    setSize(tester, 400);
    await tester.pumpWidget(
        host(RunLinesTable(lines: [line()], onOpen: (_) {})));
    expect(find.byType(DataTable), findsNothing);
    expect(find.textContaining('LOP 2d'), findsOneWidget);
  });

  test('parseOpeningRows handles header, tabs and rupee strings', () {
    final rows = parseOpeningRows(
        'Employee ID, Taxable gross, TDS, PT\nEITF014, 1200000, 90000, 1600\nEITF015\t640000\t0');
    expect(rows.length, 2);
    expect(rows.first['employeeCode'], 'EITF014');
    expect(rows.first['taxableGross'], 1200000);
    expect(rows.last, {
      'employeeCode': 'EITF015',
      'taxableGross': 640000,
      'tdsDeducted': 0,
      'professionalTax': 0,
    });
  });

  test('report cell formatting', () {
    expect(formatCell('netPay', 1234.5), '₹1,234.50');
    expect(formatCell('lateMinutes', 12), '12');
    expect(humanize('employeeCode'), 'Employee Code');
  });
}
