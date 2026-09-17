export const USER_CSV_TEMPLATE = `name,email,role,status,password,diploma,academic_scope
Jane Student,jane.student@gmail.com,student,active,Mastery1@,Full Stack,Cohort A
John Instructor,john.instructor@gmail.com,instructor,active,Mastery1@,Full Stack,Cohort A
`

export const downloadUserCsvTemplate = () => {
  const blob = new Blob([USER_CSV_TEMPLATE], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'mastery-users-import-template.csv'
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
}
