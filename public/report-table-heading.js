import {drawCompanyPdfLogo} from './company-export-brand.js';

const headingColors={background:[17,29,45],company:[232,214,172],text:[231,236,242],section:[242,234,211]};

export function drawReportTableHeading(doc,{margin,height,company,logo,marketplaceLogo,title,context,section,colors=headingColors}){
 const right=doc.internal.pageSize.getWidth()-margin;
 const logos=[logo,marketplaceLogo].filter(Boolean);
 const textX=margin+4+logos.length*50,textWidth=right-textX-6;
 doc.setFont('NotoSans');
 doc.setFillColor(...colors.background);doc.rect(margin,0,right-margin,height,'F');
 logos.forEach((asset,index)=>drawCompanyPdfLogo(doc,asset,margin+4+index*50,8,44,17.6));
 const line=(value,y,size,color)=>{
  if(!value)return;
  doc.setTextColor(...color);
  doc.setFontSize(size);
  doc.setFontSize(Math.min(size,size*textWidth/Math.max(1,doc.getTextWidth(value))));
  doc.text(value,textX,y);
 };
 line(company,12,14,colors.company);
 line(title,20,11,colors.text);
 line(context,27,8,colors.text);
 line(section,35,12,colors.section);
}
